<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Config\Database;
use PDO;
use RuntimeException;

/**
 * GeminiService calls Google's Gemini REST API (`generateContent`) strictly from the PHP backend.
 *
 * Security & Safety Architecture:
 * - `GEMINI_API_KEY` is read exclusively from server `.env` and is NEVER returned in responses or exposed to Android/JS.
 * - No personal user identifiers (email, phone, DOB, exact GPS) are sent to Gemini; only the user's district name
 *   and verified public context (e.g. verified schemes, market prices, hospitals from MySQL) are supplied.
 * - Enforces strict system instructions:
 *   1. Never present AI-generated output as verified official government or medical information.
 *   2. For government schemes, include official verification links from the database when available.
 *   3. For animal health or crop disease/treatment questions, provide general guidance only, never prescribe
 *      dangerous medication dosages or claim guaranteed outcomes, and always advise consulting a qualified
 *      veterinarian (or dialing 1962) or local Agriculture Officer.
 */
final class GeminiService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Generate a bilingual Tamil or English response for the user's question.
     *
     * @param array<int, array{sender_role: string, message_text: string}> $recentHistory
     * @return array{reply_text: string, detected_language: string, topic_category: string, official_links: array<int, array{title: string, url: string}>, model_used: string, safety_notice_ta: string, safety_notice_en: string}
     */
    public function generateReply(
        string $userMessage,
        string $preferredLanguage,
        ?int $districtId,
        array $recentHistory = [],
        bool $simulateFailure = false
    ): array {
        if ($simulateFailure) {
            throw new RuntimeException('Simulated Gemini API service outage.');
        }

        $detectedLang = self::detectLanguage($userMessage, $preferredLanguage);
        $topicCategory = self::classifyTopic($userMessage);
        $dbContext = $this->gatherVerifiedDatabaseContext($districtId, $topicCategory);

        $apiKey = (string) Config::get('gemini', 'api_key', '');
        $model = (string) Config::get('gemini', 'model', 'gemini-2.5-flash');
        if ($model === '') {
            $model = 'gemini-2.5-flash';
        }

        $hasLiveKey = ($apiKey !== '' && $apiKey !== 'YOUR_GEMINI_API_KEY_HERE' && strlen($apiKey) >= 20);

        if ($hasLiveKey) {
            try {
                $replyText = $this->callGoogleGeminiApi(
                    $apiKey,
                    $model,
                    $userMessage,
                    $detectedLang,
                    $topicCategory,
                    $dbContext,
                    $recentHistory
                );
                $modelUsed = $model;
            } catch (\Throwable) {
                $replyText = $this->buildDatabaseGroundedReply(
                    $userMessage,
                    $detectedLang,
                    $topicCategory,
                    $dbContext
                );
                $modelUsed = $model . ' (verified-fallback)';
            }
        } else {
            // When GEMINI_API_KEY is not yet configured in .env, provide an accurate, safety-compliant
            // response grounded in the verified MySQL database records + domain guidance, and note .env key status.
            $replyText = $this->buildDatabaseGroundedReply(
                $userMessage,
                $detectedLang,
                $topicCategory,
                $dbContext
            );
            $modelUsed = $model . ' (local-verified-knowledge)';
        }

        // Enforce mandatory safety footer for veterinary, agricultural treatment, or scheme queries
        $replyText = $this->appendMandatorySafetyGuidance(
            $replyText,
            $detectedLang,
            $topicCategory,
            $dbContext['official_links']
        );

        return [
            'reply_text' => $replyText,
            'detected_language' => $detectedLang,
            'topic_category' => $topicCategory,
            'official_links' => $dbContext['official_links'],
            'model_used' => $modelUsed,
            'safety_notice_ta' => 'குறிப்பு: இது AI உருவாக்கிய பொதுவான வழிகாட்டுதல் மட்டுமே; அதிகாரப்பூர்வத் தகவலாகக் கருத வேண்டாம். AI பதில்களில் பிழைகள் இருக்கலாம்.',
            'safety_notice_en' => 'Notice: AI responses are for general guidance only, are not verified official information, and may contain errors.',
        ];
    }

    /**
     * Detect whether the message/response should be in Tamil ('ta') or English ('en').
     */
    public static function detectLanguage(string $text, string $fallbackLang = 'ta'): string
    {
        // Check for Tamil Unicode block (\x{0B80}-\x{0BFF})
        if (preg_match('/[\x{0B80}-\x{0BFF}]/u', $text)) {
            return 'ta';
        }
        // If user explicitly asked in Latin letters and selected English, or wrote an English sentence
        if ($fallbackLang === 'en' || preg_match('/^[A-Za-z0-9\s\?\.\,\!\-\'\/]+$/', trim($text))) {
            // Check if user explicitly asked to answer in Tamil
            if (stripos($text, 'in tamil') !== false || stripos($text, 'tamil') !== false && stripos($text, 'explain in tamil') !== false) {
                return 'ta';
            }
            return 'en';
        }
        return ($fallbackLang === 'en') ? 'en' : 'ta';
    }

    /**
     * Classify the question into one of the 6 supported domains.
     */
    public static function classifyTopic(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');

        if (preg_match('/(திட்டம்|மானியம்|அரசு|scheme|subsidy|pm-kisan|insurance|காப்பீடு|உதவித்தொகை)/u', $lower)) {
            return 'government_schemes';
        }
        if (preg_match('/(மாடு|ஆடு|கோழி|கால்நடை|தடுப்பூசி|கோமாரி|மருத்துவமனை|1962|cattle|cow|goat|chicken|livestock|vet|vaccine|fmd|ppr|milk|பால்)/u', $lower)) {
            return 'livestock';
        }
        if (preg_match('/(விவசாயம்|பயிர்|நெல்|மிளகாய்|உரம்|பூச்சி|மண்|பாசனம்|விலை|சந்தை|agriculture|crop|paddy|chilli|fertilizer|pest|irrigation|market|mandi|farming)/u', $lower)) {
            return 'agriculture';
        }
        if (preg_match('/(வானிலை|மழை|மின்னல்|இடி|வெப்பம்|காற்று|புயல்|weather|rain|lightning|thunder|temperature|forecast|monsoon)/u', $lower)) {
            return 'weather';
        }
        if (preg_match('/(நெடுஞ்சாலை|சாலை|விபத்து|ஓட்டுநர்|இரவு|தூக்கம்|வேகம்|108|1033|highway|road|driving|accident|night|drowsy|speed|toll|brake)/u', $lower)) {
            return 'road_safety';
        }

        return 'general';
    }

    /**
     * Call Google's official Gemini `generateContent` REST endpoint over HTTPS.
     *
     * @param array<string, mixed> $dbContext
     * @param array<int, array{sender_role: string, message_text: string}> $recentHistory
     */
    private function callGoogleGeminiApi(
        string $apiKey,
        string $model,
        string $userMessage,
        string $targetLanguage,
        string $topicCategory,
        array $dbContext,
        array $recentHistory
    ): string {
        $timeout = (int) Config::get('gemini', 'timeout_seconds', 18);
        $endpoint = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            rawurlencode($model),
            rawurlencode($apiKey)
        );

        $langInstruction = ($targetLanguage === 'ta')
            ? 'Respond primarily in clear, friendly, respectful Tamil (தமிழ்) suitable for Tamil Nadu farmers, livestock owners, and highway drivers.'
            : 'Respond in clear, friendly, concise English suitable for users in Tamil Nadu.';

        $systemPrompt = "You are 'Ungalin Nanban AI – உங்களின் நண்பன் AI', a helpful assistant for Tamil Nadu farmers, livestock owners, rural citizens, and highway drivers.\n"
            . "STRICT SAFETY RULES:\n"
            . "1. {$langInstruction}\n"
            . "2. Never claim your response is official government verification or guaranteed medical/veterinary diagnosis.\n"
            . "3. For livestock illness, vaccination, or crop pest/chemical questions: provide only safe general care tips, NEVER prescribe dangerous chemical or drug dosages, NEVER guarantee treatment outcomes, and explicitly advise consulting a qualified Government Veterinarian (or dialing 1962) or local Agriculture Officer (வேளாண்மை அலுவலர்).\n"
            . "4. For government schemes: do not promise eligibility or approval; refer the user to official links provided in the verified database context below.\n"
            . "5. For highway safety: remind drivers never to use their phone while the vehicle is moving and to stop at a safe location to rest if tired.\n"
            . "VERIFIED TAMIL NADU DATABASE CONTEXT:\n"
            . $dbContext['context_summary'];

        $contents = [];
        foreach ($recentHistory as $turn) {
            $role = ($turn['sender_role'] ?? 'user') === 'assistant' ? 'model' : 'user';
            $txt = trim((string) ($turn['message_text'] ?? ''));
            if ($txt !== '') {
                $contents[] = [
                    'role' => $role,
                    'parts' => [['text' => mb_substr($txt, 0, 800, 'UTF-8')]],
                ];
            }
        }

        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $userMessage]],
        ];

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0.4,
                'maxOutputTokens' => 700,
            ],
        ];

        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize HTTPS client for Gemini API.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $rawBody = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($rawBody === false) {
            throw new RuntimeException('Gemini API network timeout or connection failure: ' . $curlErr);
        }

        $decoded = json_decode((string) $rawBody, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            $apiErrMsg = is_array($decoded) ? ($decoded['error']['message'] ?? 'Upstream Gemini API error') : 'Invalid JSON from Gemini API';
            // Scrub any accidental key echo
            $apiErrMsg = preg_replace('/AIza[0-9A-Za-z\-_]{20,}/', '[REDACTED]', (string) $apiErrMsg);
            throw new RuntimeException('Gemini API request failed (HTTP ' . $httpCode . '): ' . $apiErrMsg);
        }

        $candidateText = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if (!is_string($candidateText) || trim($candidateText) === '') {
            throw new RuntimeException('Gemini API returned an empty response.');
        }

        return trim($candidateText);
    }

    /**
     * Query non-sensitive public records from MySQL (`districts`, `government_schemes`, `market_prices`,
     * `vaccination_camps`, `veterinary_hospitals`) to ground the assistant's answer.
     *
     * @return array{context_summary: string, official_links: array<int, array{title: string, url: string}>, district_name_ta: string, district_name_en: string}
     */
    private function gatherVerifiedDatabaseContext(?int $districtId, string $topicCategory): array
    {
        $districtTa = 'தமிழ்நாடு';
        $districtEn = 'Tamil Nadu';

        if ($districtId !== null && $districtId > 0) {
            $dStmt = $this->db->prepare('SELECT name_en, name_ta FROM districts WHERE id = :id LIMIT 1');
            $dStmt->execute([':id' => $districtId]);
            $dRow = $dStmt->fetch();
            if ($dRow !== false) {
                $districtEn = (string) $dRow['name_en'];
                $districtTa = (string) $dRow['name_ta'];
            }
        }

        $lines = ["User District: {$districtEn} ({$districtTa})"];
        $officialLinks = [];

        // 1. Verified Published Government Schemes
        $sStmt = $this->db->query(
            "SELECT scheme_title, department, benefits, application_url, source_url, last_verified_date
             FROM government_schemes
             WHERE status = 'published'
             ORDER BY last_verified_date DESC, id DESC
             LIMIT 4"
        );
        $schemes = $sStmt !== false ? $sStmt->fetchAll() : [];
        if ($schemes !== []) {
            $lines[] = 'Verified Government Schemes in DB:';
            foreach ($schemes as $s) {
                $url = !empty($s['application_url']) ? (string) $s['application_url'] : (string) $s['source_url'];
                $lines[] = sprintf(
                    '- %s (%s): %s | Official URL: %s (Verified: %s)',
                    $s['scheme_title'],
                    $s['department'],
                    $s['benefits'],
                    $url,
                    $s['last_verified_date']
                );
                if ($url !== '') {
                    $officialLinks[] = [
                        'title' => (string) $s['scheme_title'],
                        'url' => $url,
                    ];
                }
            }
        }

        // 2. Verified Market Prices
        $mStmt = $this->db->query(
            'SELECT m.product_name, m.market_name, m.price, m.unit, m.price_date, d.name_en AS district_en
             FROM market_prices m
             INNER JOIN districts d ON d.id = m.district_id
             WHERE m.is_archived = 0
             ORDER BY m.price_date DESC, m.id DESC
             LIMIT 5'
        );
        $prices = $mStmt !== false ? $mStmt->fetchAll() : [];
        if ($prices !== []) {
            $lines[] = 'Recent Verified Market Prices in DB:';
            foreach ($prices as $p) {
                $lines[] = sprintf(
                    '- %s at %s (%s): INR %s (%s) on %s',
                    strtoupper((string) $p['product_name']),
                    $p['market_name'],
                    $p['district_en'],
                    $p['price'],
                    $p['unit'],
                    $p['price_date']
                );
            }
        }

        // 3. Upcoming Vaccination Camps
        $cStmt = $this->db->query(
            "SELECT c.camp_title, c.animal_type, c.vaccine_name, c.venue, c.camp_date, c.contact_number, d.name_en AS district_en
             FROM vaccination_camps c
             INNER JOIN districts d ON d.id = c.district_id
             WHERE c.status = 'published' AND c.camp_date >= CURDATE()
             ORDER BY c.camp_date ASC
             LIMIT 3"
        );
        $camps = $cStmt !== false ? $cStmt->fetchAll() : [];
        if ($camps !== []) {
            $lines[] = 'Upcoming Vaccination Camps in DB:';
            foreach ($camps as $c) {
                $lines[] = sprintf(
                    '- %s (%s for %s) at %s, %s on %s (Contact: %s)',
                    $c['camp_title'],
                    $c['vaccine_name'],
                    $c['animal_type'],
                    $c['venue'],
                    $c['district_en'],
                    $c['camp_date'],
                    $c['contact_number']
                );
            }
        }

        return [
            'context_summary' => implode("\n", $lines),
            'official_links' => $officialLinks,
            'district_name_ta' => $districtTa,
            'district_name_en' => $districtEn,
        ];
    }

    /**
     * Build a grounded, safety-compliant Tamil or English response when running in local/development mode
     * without an external paid Gemini key or when answering directly from verified MySQL records.
     *
     * @param array<string, mixed> $dbContext
     */
    private function buildDatabaseGroundedReply(
        string $userMessage,
        string $lang,
        string $topic,
        array $dbContext
    ): string {
        $isTa = ($lang === 'ta');
        $distName = $isTa ? $dbContext['district_name_ta'] : $dbContext['district_name_en'];

        return match ($topic) {
            'government_schemes' => $isTa
                ? "வணக்கம்! உங்களின் நண்பன் AI உதவியாளர் ({$distName} மாவட்டம்) வழங்கும் அரசு திட்ட வழிகாட்டுதல்:\n\n"
                    . "• விவசாயிகள் மற்றும் கால்நடை வளர்ப்போர் தங்கள் மாவட்ட வேளாண்மை விரிவாக்க மையம் அல்லது உழவர் செயலியில் ஆதார், சிட்டா/அடங்கல் மற்றும் வங்கி கணக்கு விவரங்களுடன் விண்ணப்பிக்கலாம்.\n"
                    . "• செயலியின் 'அரசு திட்டங்கள்' பிரிவில் சரிபார்க்கப்பட்ட திட்ட விவரங்கள் மற்றும் அதிகாரப்பூர்வ இணையதள இணைப்புகள் கொடுக்கப்பட்டுள்ளன."
                : "Hello from Ungalin Nanban AI ({$distName})! Here is general guidance on Government Schemes:\n\n"
                    . "• Farmers and livestock owners can apply for state and central agricultural subsidies through the official Tamil Nadu Agrisnet portal or their block Agricultural Extension Centre using Aadhaar, land Patta/Chitta, and bank passbook details.\n"
                    . "• Please check the 'Government Schemes' screen in the app for verified scheme records and official application links.",

            'livestock' => $isTa
                ? "வணக்கம்! கால்நடை பராமரிப்பு குறித்த பொதுவான வழிகாட்டுதல்:\n\n"
                    . "• ஆடு மற்றும் மாடுகளுக்கு சுத்தமான குடிநீர், காற்றோட்டமான கொட்டகை மற்றும் பருவகாலத் தடுப்பூசிகள் (கோமாரி நோய் - FMD, ஆட்டுக்கொல்லி நோய் - PPR) மிகவும் அவசியம்.\n"
                    . "• கால்நடைகளுக்கு காய்ச்சல், தீவனம் உட்கொள்ளாமை அல்லது திடீர் உடல்நலக் குறைவு ஏற்பட்டால், சுயமாக மருந்து அளவுகளைக் கொடுக்க வேண்டாம்.\n"
                    . "• உடனடியாக அருகிலுள்ள அரசு கால்நடை மருத்துவரை அணுகவும் அல்லது 1962 கால்நடை ஆம்புலன்ஸ் எண்ணை அழைக்கவும்."
                : "Hello from Ungalin Nanban AI! Here is general livestock care guidance:\n\n"
                    . "• Ensure clean drinking water, dry and ventilated shelter, and timely seasonal vaccinations (such as FMD and PPR) as advised by your local veterinary dispensary.\n"
                    . "• If an animal shows fever, loss of appetite, or distress, do not administer unverified medication dosages.\n"
                    . "• Please consult a qualified Government Veterinarian immediately or call the 1962 Veterinary Ambulance helpline.",

            'agriculture' => $isTa
                ? "வணக்கம்! விவசாயம் மற்றும் பயிர் பராமரிப்பு குறித்த பொதுவான வழிகாட்டுதல் ({$distName}):\n\n"
                    . "• விதைப்பு மற்றும் உரமிடுவதற்கு முன்பு மண் பரிசோதனை செய்து, மழை முன்னறிவிப்பை ('வானிலை எச்சரிக்கை' பிரிவு) சரிபார்க்கவும்.\n"
                    . "• பயிர்களில் பூச்சி அல்லது நோய் தாக்குதல் காணப்பட்டால், ஆபத்தான இரசாயன அளவுகளைத் தவிர்த்து, உங்கள் வட்டார வேளாண்மை அலுவலரின் (Agriculture Officer) நேரடி ஆலோசனையைப் பெறவும்.\n"
                    . "• இன்றைய நெல், வரமிளகாய் மற்றும் கால்நடை விலைகளை 'சந்தை விலை' பிரிவில் காணலாம்."
                : "Hello from Ungalin Nanban AI ({$distName})! Here is general agricultural guidance:\n\n"
                    . "• Check the 'Weather Alerts' screen before irrigation, fertilizer application, or harvesting to avoid heavy rain losses.\n"
                    . "• For crop pests or plant diseases, avoid unverified chemical dosages and consult your block Agriculture Officer for recommended integrated pest management.\n"
                    . "• You can view verified regulated market prices for Paddy, Red Chilli, Goat, Cow, and Chicken in the 'Market Prices' section.",

            'weather' => $isTa
                ? "வணக்கம்! வானிலை மற்றும் விவசாயப் பாதுகாப்பு வழிகாட்டுதல்:\n\n"
                    . "• செயலியின் 'வானிலை எச்சரிக்கை' பிரிவில் உங்கள் மாவட்டத்தின் நேரடி வெப்பநிலை, ஈரப்பதம், மழை வாய்ப்பு மற்றும் 5-நாள் முன்னறிவிப்பைப் பார்க்கலாம்.\n"
                    . "• இடி மின்னல் எச்சரிக்கை இருக்கும்போது வயல்வெளிகள், மரத்தடிகள் மற்றும் நீர்நிலைகளில் நிற்பதைத் தவிர்த்து பாதுகாப்பான கட்டிடத்திற்குள் செல்லவும்."
                : "Hello from Ungalin Nanban AI! Weather & field safety guidance:\n\n"
                    . "• Open the 'Weather and Rain Alerts' screen in the app to view live temperature, humidity, wind speed, rain probability, and the 5-day forecast for your district.\n"
                    . "• During thunderstorm or lightning advisories, avoid open fields, tall trees, and water bodies, and postpone spraying or harvesting.",

            'road_safety' => $isTa
                ? "வணக்கம்! நெடுஞ்சாலை மற்றும் இரவு நேரப் பயணப் பாதுகாப்பு வழிகாட்டுதல்:\n\n"
                    . "• நெடுஞ்சாலையில் பயணிக்கும்போது செயலியில் 'ஓட்டுநர் பயன்முறையை' (Driving Mode) இயக்கவும்; 1 கி.மீ தொலைவில் உள்ள அபாய வளைவுகள் மற்றும் விபத்துப் பகுதிகளைக் குரல் மூலம் அறியலாம்.\n"
                    . "• இரவு 11:00 மணி முதல் அதிகாலை 4:00 மணி வரை இரவு நேர விழிப்புணர்வு சோதனையைப் பயன்படுத்தவும். தூக்கக் கலக்கம் அல்லது சோர்வு ஏற்பட்டால் உடனடியாக பாதுகாப்பான இடத்தில் வாகனத்தை நிறுத்தி ஓய்வெடுக்கவும்.\n"
                    . "• அவசர உதவிக்கு: ஆம்புலன்ஸ் 108, நெடுஞ்சாலை உதவி 1033."
                : "Hello from Ungalin Nanban AI! Highway & night driving safety guidance:\n\n"
                    . "• Enable 'Driving Mode' in the Highway Safety screen to receive hands-free voice warnings 1 km ahead of accident blackspots and dangerous curves.\n"
                    . "• Between 11:00 PM and 4:00 AM, Night Driving Check-in helps remind you to stay alert. If you feel drowsy or fatigued, pull over at a safe location and rest immediately.\n"
                    . "• Emergency Helplines: 108 (Ambulance) and 1033 (National Highway Helpline).",

            default => $isTa
                ? "வணக்கம்! நான் உங்களின் நண்பன் AI (Ungalin Nanban AI). விவசாயம், கால்நடை பராமரிப்பு, வானிலை, அரசு திட்டங்கள், சந்தை விலைகள் மற்றும் நெடுஞ்சாலை பாதுகாப்பு குறித்து உங்களுக்கு உதவத் தயாராக உள்ளேன். உங்கள் கேள்விகளைத் தமிழிலோ ஆங்கிலத்திலோ கேட்கலாம்."
                : "Hello! I am Ungalin Nanban AI (உங்களின் நண்பன் AI). I can help you with general guidance on Tamil Nadu agriculture, livestock care, weather precautions, government schemes, market prices, and highway safety in Tamil or English.",
        };
    }

    /**
     * Append mandatory safety disclaimers and official scheme links when applicable.
     *
     * @param array<int, array{title: string, url: string}> $officialLinks
     */
    private function appendMandatorySafetyGuidance(
        string $replyText,
        string $lang,
        string $topic,
        array $officialLinks
    ): string {
        $isTa = ($lang === 'ta');
        $out = trim($replyText);

        if ($topic === 'government_schemes' && $officialLinks !== []) {
            $out .= "\n\n" . ($isTa ? 'அதிகாரப்பூர்வ அரசு இணைப்புகள் (Official Links):' : 'Official Verification Links:');
            foreach (array_slice($officialLinks, 0, 3) as $link) {
                $out .= "\n• " . $link['title'] . ': ' . $link['url'];
            }
        }

        if ($topic === 'livestock' || $topic === 'agriculture') {
            $vetNotice = $isTa
                ? "\n\n⚠️ பாதுகாப்புக் குறிப்பு: தீவிர கால்நடை உடல்நலக் குறைவு அல்லது பயிர் நோய்களுக்கு தகுதிவாய்ந்த அரசு கால்நடை மருத்துவர் (1962) அல்லது வேளாண்மை அலுவலரை நேரில் அணுகவும்."
                : "\n\n⚠️ Safety Note: For serious livestock illness or crop treatment, always consult a qualified Government Veterinarian (1962) or Agriculture Officer.";
            if (mb_strpos($out, '1962') === false && mb_strpos($out, 'Veterinarian') === false && mb_strpos($out, 'மருத்துவர்') === false) {
                $out .= $vetNotice;
            }
        }

        return $out;
    }

    /**
     * Return categorized suggested questions in Tamil and English for the AI Assistant UI.
     *
     * @return array<int, array{category: string, label_ta: string, label_en: string, question_ta: string, question_en: string}>
     */
    public static function getSuggestedQuestions(): array
    {
        return [
            [
                'category' => 'agriculture',
                'label_ta' => '🌾 விவசாயம்',
                'label_en' => '🌾 Agriculture',
                'question_ta' => 'நெல் மற்றும் வரமிளகாய் சாகுபடியில் மழைக்காலப் பாதுகாப்பு முறைகள் என்ன?',
                'question_en' => 'What are the best monsoon crop protection tips for Paddy and Red Chilli farmers?',
            ],
            [
                'category' => 'livestock',
                'label_ta' => '🐄 கால்நடை பராமரிப்பு',
                'label_en' => '🐄 Livestock Care',
                'question_ta' => 'ஆடு மற்றும் மாடுகளுக்கு கோமாரி நோய் (FMD) தடுப்பூசி மற்றும் பராமரிப்பு முறைகள் யாவை?',
                'question_en' => 'What general preventive care and FMD vaccination guidance should cattle and goat owners follow?',
            ],
            [
                'category' => 'weather',
                'label_ta' => '⛈️ வானிலை',
                'label_en' => '⛈️ Weather',
                'question_ta' => 'இடி மின்னல் மற்றும் கனமழை நேரத்தில் விவசாயிகள் வயலில் எடுக்க வேண்டிய பாதுகாப்பு நடவடிக்கைகள் என்ன?',
                'question_en' => 'What safety precautions should farmers take during heavy rain and lightning alerts?',
            ],
            [
                'category' => 'government_schemes',
                'label_ta' => '🏛️ அரசு திட்டங்கள்',
                'label_en' => '🏛️ Government Schemes',
                'question_ta' => 'தமிழ்நாடு விவசாயிகள் மற்றும் கால்நடை வளர்ப்போருக்கான அரசு மானியத் திட்டங்களுக்கு எவ்வாறு விண்ணப்பிப்பது?',
                'question_en' => 'How can Tamil Nadu farmers check official links and apply for agricultural schemes?',
            ],
            [
                'category' => 'road_safety',
                'label_ta' => '🚗 சாலைப் பாதுகாப்பு',
                'label_en' => '🚗 Road Safety',
                'question_ta' => 'இரவு நேர நெடுஞ்சாலைப் பயணத்தில் தூக்கக் கலக்கம் மற்றும் விபத்துகளைத் தவிர்க்க முக்கிய வழிகள் என்ன?',
                'question_en' => 'What are the key night driving safety rules on Tamil Nadu highways?',
            ],
            [
                'category' => 'general',
                'label_ta' => '💡 பொது அறிவு',
                'label_en' => '💡 General Knowledge',
                'question_ta' => 'உங்களின் நண்பன் செயலியில் உள்ள அவசர உதவி எண்கள் (108, 1033, 1962) மற்றும் சேவைகள் யாவை?',
                'question_en' => 'What emergency helplines (108, 1033, 1962) and rural services are available in Ungalin Nanban?',
            ],
        ];
    }
}
