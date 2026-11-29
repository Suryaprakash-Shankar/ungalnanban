<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Config;
use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Services\GeminiService;
use App\Services\RateLimiter;
use App\Services\Response;
use App\Services\Validator;
use PDO;
use Throwable;

/**
 * AssistantController handles Phase 7 Gemini AI Assistant endpoints:
 * - POST /api/assistant/chat
 * - GET /api/assistant/history
 * - DELETE /api/assistant/history
 *
 * Security Rules:
 * - Requires authenticated user session (`AuthMiddleware::requireAuth()`).
 * - Enforces per-user rate limiting (per-minute and per-hour) using `RateLimiter`.
 * - Enforces strict message character limits and conversation history window limits.
 * - Never exposes `GEMINI_API_KEY` or sends sensitive user PII to Gemini.
 */
final class AssistantController
{
    private PDO $db;
    private RateLimiter $rateLimiter;

    public function __construct()
    {
        $this->db = Database::getConnection();
        $this->rateLimiter = new RateLimiter($this->db);
    }

    /**
     * GET /api/assistant/history
     * Returns the authenticated user's recent conversation messages and suggested questions.
     */
    public function history(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $conversation = $this->getOrCreateActiveConversation($userId, (string) ($auth['user']['preferred_language'] ?? 'ta'));

        $stmt = $this->db->prepare(
            'SELECT id, conversation_id, sender_role, topic_category, message_text, language, created_at
             FROM assistant_messages
             WHERE conversation_id = :cid AND user_id = :uid
             ORDER BY id ASC
             LIMIT 50'
        );
        $stmt->execute([
            ':cid' => (int) $conversation['id'],
            ':uid' => $userId,
        ]);

        Response::success('Assistant conversation history retrieved.', [
            'conversation_id' => (int) $conversation['id'],
            'messages' => $stmt->fetchAll(),
            'suggested_questions' => GeminiService::getSuggestedQuestions(),
            'safety_notice_ta' => 'குறிப்பு: AI பதில்களில் பிழைகள் இருக்கலாம். அதிகாரப்பூர்வத் தகவலுக்கு அரசு இணைப்புகளையும், மருத்துவத் தேவைக்கு தகுதிவாய்ந்த மருத்துவரையும் அணுகவும்.',
            'safety_notice_en' => 'Notice: AI responses may contain errors. Always verify schemes via official links and consult a qualified veterinarian or agriculture officer for serious issues.',
        ]);
    }

    /**
     * POST /api/assistant/chat
     */
    public function chat(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $user = $auth['user'];
        $userId = (int) $user['id'];

        // Check if user has disabled AI Assistant in their greeting/assistant preferences
        $prefStmt = $this->db->prepare('SELECT ai_assistant_enabled FROM user_greeting_preferences WHERE user_id = :uid LIMIT 1');
        $prefStmt->execute([':uid' => $userId]);
        $prefRow = $prefStmt->fetch();
        if ($prefRow !== false && (int) $prefRow['ai_assistant_enabled'] === 0) {
            Response::error(
                'AI உதவியாளர் உங்கள் அமைப்புகளில் முடக்கப்பட்டுள்ளது. (AI Assistant is currently disabled in your user settings.)',
                403
            );
        }

        // Enforce per-user rate limits
        $maxPerMinute = (int) Config::get('gemini', 'rate_limit_per_minute', 12);
        $maxPerHour = (int) Config::get('gemini', 'rate_limit_per_hour', 80);
        $rateKey = 'ai_chat_user:' . $userId;

        if (
            $this->rateLimiter->isRateLimited($rateKey, 'assistant_chat_min', $maxPerMinute, 60)
            || $this->rateLimiter->isRateLimited($rateKey, 'assistant_chat_hr', $maxPerHour, 3600)
        ) {
            Response::error(
                'அதிக எண்ணிக்கையிலான கேள்விகள் அனுப்பப்பட்டுள்ளன. தயவுசெய்து 1 நிமிடம் கழித்து மீண்டும் முயற்சிக்கவும். (Rate limit exceeded. Please wait a moment before sending another question.)',
                429
            );
        }

        $body = Validator::getJsonBody();
        $maxChars = (int) Config::get('gemini', 'max_message_chars', 1000);
        $rawMessage = isset($body['message']) && is_string($body['message']) ? trim(strip_tags($body['message'])) : '';

        if ($rawMessage === '') {
            Response::error('தயவுசெய்து உங்கள் கேள்வியை உள்ளிடவும். (Please enter a question.)', 422, [
                'message' => 'Question message cannot be empty.',
            ]);
        }

        if (mb_strlen($rawMessage, 'UTF-8') > $maxChars) {
            Response::error(
                sprintf('கேள்வி %d எழுத்துகளுக்குள் இருக்க வேண்டும். (Message cannot exceed %d characters.)', $maxChars, $maxChars),
                422,
                ['message' => 'Message exceeds maximum allowed length.']
            );
        }

        $requestedLang = isset($body['language']) && in_array($body['language'], ['ta', 'en'], true)
            ? (string) $body['language']
            : (string) ($user['preferred_language'] ?? 'ta');

        $simulateError = !empty($body['simulate_error']);

        // Record rate-limit usage
        $this->rateLimiter->record($rateKey, 'assistant_chat_min');
        $this->rateLimiter->record($rateKey, 'assistant_chat_hr');

        $conversation = $this->getOrCreateActiveConversation($userId, $requestedLang);
        $conversationId = (int) $conversation['id'];

        // Load limited recent history turns for context (default 8 turns)
        $maxHistoryTurns = (int) Config::get('gemini', 'max_history_turns', 8);
        $histStmt = $this->db->prepare(
            'SELECT sender_role, message_text
             FROM assistant_messages
             WHERE conversation_id = :cid AND user_id = :uid
             ORDER BY id DESC
             LIMIT :lim'
        );
        $histStmt->bindValue(':cid', $conversationId, PDO::PARAM_INT);
        $histStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $histStmt->bindValue(':lim', $maxHistoryTurns, PDO::PARAM_INT);
        $histStmt->execute();
        $recentHistory = array_reverse($histStmt->fetchAll());

        $districtId = isset($user['district_id']) && is_numeric($user['district_id'])
            ? (int) $user['district_id']
            : null;

        try {
            $gemini = new GeminiService();
            $result = $gemini->generateReply(
                $rawMessage,
                $requestedLang,
                $districtId,
                $recentHistory,
                $simulateError
            );
        } catch (Throwable $e) {
            Response::error(
                'AI சேவையை தற்போது தொடர்பு கொள்ள முடியவில்லை. சற்று கழித்து மீண்டும் முயற்சிக்கவும். (Unable to generate AI response right now. Please try again shortly.)',
                503
            );
        }

        // Store user question and assistant response in `assistant_messages`
        $insStmt = $this->db->prepare(
            'INSERT INTO assistant_messages (
                conversation_id,
                user_id,
                sender_role,
                topic_category,
                message_text,
                language,
                model_used
             ) VALUES (
                :cid,
                :uid,
                :role,
                :topic,
                :txt,
                :lang,
                :model
             )'
        );

        $insStmt->execute([
            ':cid' => $conversationId,
            ':uid' => $userId,
            ':role' => 'user',
            ':topic' => $result['topic_category'],
            ':txt' => $rawMessage,
            ':lang' => $result['detected_language'],
            ':model' => null,
        ]);
        $userMsgId = (int) $this->db->lastInsertId();

        $insStmt->execute([
            ':cid' => $conversationId,
            ':uid' => $userId,
            ':role' => 'assistant',
            ':topic' => $result['topic_category'],
            ':txt' => $result['reply_text'],
            ':lang' => $result['detected_language'],
            ':model' => $result['model_used'],
        ]);
        $assistantMsgId = (int) $this->db->lastInsertId();

        // Update conversation timestamp
        $this->db->prepare('UPDATE assistant_conversations SET updated_at = NOW(), language = :lang WHERE id = :cid')
            ->execute([':lang' => $result['detected_language'], ':cid' => $conversationId]);

        Response::success('AI response generated.', [
            'conversation_id' => $conversationId,
            'user_message' => [
                'id' => $userMsgId,
                'sender_role' => 'user',
                'message_text' => $rawMessage,
                'language' => $result['detected_language'],
            ],
            'assistant_message' => [
                'id' => $assistantMsgId,
                'sender_role' => 'assistant',
                'topic_category' => $result['topic_category'],
                'message_text' => $result['reply_text'],
                'language' => $result['detected_language'],
                'official_links' => $result['official_links'],
            ],
            'safety_notice_ta' => $result['safety_notice_ta'],
            'safety_notice_en' => $result['safety_notice_en'],
        ]);
    }

    /**
     * DELETE /api/assistant/history
     * Clears the authenticated user's conversation history.
     */
    public function clearHistory(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $stmt = $this->db->prepare('DELETE FROM assistant_conversations WHERE user_id = :uid');
        $stmt->execute([':uid' => $userId]);

        Response::success(
            'உரையாடல் வரலாறு அழிக்கப்பட்டது. (Chat history cleared successfully.)',
            ['cleared' => true]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getOrCreateActiveConversation(int $userId, string $language): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM assistant_conversations WHERE user_id = :uid AND is_active = 1 ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();

        if ($row !== false) {
            return $row;
        }

        $lang = ($language === 'en') ? 'en' : 'ta';
        $ins = $this->db->prepare(
            "INSERT INTO assistant_conversations (user_id, title, language, is_active)
             VALUES (:uid, 'Ungalin Nanban AI – உங்களின் நண்பன் AI', :lang, 1)"
        );
        $ins->execute([
            ':uid' => $userId,
            ':lang' => $lang,
        ]);

        $newId = (int) $this->db->lastInsertId();
        return [
            'id' => $newId,
            'user_id' => $userId,
            'title' => 'Ungalin Nanban AI – உங்களின் நண்பன் AI',
            'language' => $lang,
            'is_active' => 1,
        ];
    }
}
