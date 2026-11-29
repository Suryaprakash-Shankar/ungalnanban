# Ungalin Nanban — REST API Documentation

Base URL (Local): `http://localhost:8000/api`  
Base URL (Emulator): `http://10.0.2.2:8000/api`  
Base URL (Production): `https://api.ungalinnanban.in/api`

---

## 1. Authentication Endpoints

### Request Email OTP
- **Endpoint**: `POST /api/auth/request-otp`
- **Body**:
  ```json
  { "email": "user@example.com" }
  ```
- **Response** (200 OK):
  ```json
  { "success": true, "message": "OTP sent to your email address." }
  ```

### Verify Email OTP
- **Endpoint**: `POST /api/auth/verify-otp`
- **Body**:
  ```json
  { "email": "user@example.com", "otp": "123456" }
  ```
- **Response** (200 OK):
  ```json
  { "success": true, "token": "ungalin_tok_...", "user": { "id": 1, "email": "user@example.com" } }
  ```

### Complete Registration
- **Endpoint**: `POST /api/auth/register`
- **Body**:
  ```json
  {
    "full_name": "Suryamithra",
    "email": "user@example.com",
    "mobile_number": "9876543210",
    "district_id": 21,
    "preferred_language": "ta"
  }
  ```

### Logout
- **Endpoint**: `POST /api/auth/logout`
- **Headers**: `Authorization: Bearer <token>`
- **Response** (200 OK): Revokes session in MySQL.

### Delete Account (Google Play Compliance)
- **Endpoint**: `POST /api/auth/delete-account`
- **Headers**: `Authorization: Bearer <token>`
- **Response** (200 OK): Anonymizes user profile, revokes all sessions, and cancels active listings.

---

## 2. Highway Safety & Hazards

### Get Active Hazards (Driving Mode Sync)
- **Endpoint**: `GET /api/hazards/active?district_id=21`
- **Response** (200 OK): Returns active highway hazards with coordinates, severity, and alert radius.

---

## 3. Agriculture & Livestock Services

### Weather Advisories
- **Endpoint**: `GET /api/weather?district_id=21`
- **Response** (200 OK): Returns current temperature, humidity, rain probability, wind speed, and 5-day forecast.

### Regulated Mandi Prices
- **Endpoint**: `GET /api/market-prices?district_id=21`
- **Response** (200 OK): Returns verified commodity prices for Paddy, Red Chilli, Goat, Cow, Chicken.

### Government Schemes
- **Endpoint**: `GET /api/schemes?district_id=21`
- **Response** (200 OK): Returns agricultural and livestock welfare schemes with official application URLs.

### Vaccination Camps
- **Endpoint**: `GET /api/vaccination-camps?district_id=21`
- **Response** (200 OK): Returns scheduled animal vaccination camps with venue and date.

### Veterinary Hospitals
- **Endpoint**: `GET /api/veterinary-hospitals?district_id=21&lat=9.36&lng=78.83`
- **Response** (200 OK): Returns government veterinary clinics sorted by computed driving distance.

### Livestock Marketplace
- **Endpoint**: `GET /api/marketplace/listings?district_id=21` (Public approved listings)
- **Endpoint**: `POST /api/marketplace/listings` (Authenticated; creates pending listing awaiting admin approval)
- **Endpoint**: `POST /api/marketplace/listings/{id}/sold` (Marks listing as sold)

---

## 4. AI Assistant & Greetings

### Assistant Chat
- **Endpoint**: `POST /api/assistant/chat`
- **Headers**: `Authorization: Bearer <token>`
- **Body**:
  ```json
  { "message": "ஆடுகளுக்கு பிபிஆர் தடுப்பூசி எப்போது போட வேண்டும்?", "language": "ta" }
  ```
- **Response** (200 OK): Returns bilingual Gemini AI answer with veterinarian consultation disclaimer.

### Personalized Birthday Greeting
- **Endpoint**: `GET /api/greetings/birthday`
- **Headers**: `Authorization: Bearer <token>`
- **Response** (200 OK): Returns personalized ~40-second birthday greeting script if user has consented DOB.

### Festival Greeting Cards
- **Endpoint**: `GET /api/greetings/festivals`
- **Response** (200 OK): Returns active Tamil Nadu festival templates, branding colors, and shareable greeting text.

---

## 5. Ramanathapuram 3D District Map

### Map Overview & Layer Configuration
- **Endpoint**: `GET /api/map/ramanathapuram`
- **Response** (200 OK): Returns verified landmarks, layer visibility settings, straight-line distance disclaimer, and attribution.

### Official District Boundary GeoJSON
- **Endpoint**: `GET /api/map/ramanathapuram/boundary`
- **Response** (200 OK): Returns OpenStreetMap Relation #1819773 boundary `FeatureCollection`.

### District Place Search
- **Endpoint**: `GET /api/map/ramanathapuram/search?q=Paramakudi`
- **Response** (200 OK): Returns matching towns, hospitals, mechanics, and landmarks.

### Citizen Hazard & Correction Reporting
- **Endpoint**: `POST /api/map/reports`
- **Headers**: `Authorization: Bearer <token>`
- **Body**:
  ```json
  {
    "report_type": "new_highway_hazard",
    "hazard_subtype": "pothole",
    "report_title": "NH-87 Road Damage",
    "description": "Large pothole in northbound lane",
    "latitude": 9.3649,
    "longitude": 78.8395
  }
  ```
- **Response** (201 Created): Report saved in `pending` state for admin moderation.
