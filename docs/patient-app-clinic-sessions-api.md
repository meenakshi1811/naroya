# Patient app: clinic sessions API changes

For the Flutter developer of the patient app. The doctor app has its own file.

- **Base URL:** `https://app.noraya.in` (the paths below already include `/api`)
- **Login:** send the patient token as `Authorization: Bearer <token>`.
- **This is the live server.** Use a test clinic only.

## 1. What changed

A clinic now has up to 2 sessions per weekday, for example Wednesday 09:00-14:00 and 16:00-21:00. Each session has a `session_id` that is the same every week.

**One queue = clinic + doctor + date + session.** Each queue has its own tokens and its own running token. Token 5 of the morning is not token 5 of the evening.

### What to change in the app

- Load the time tabs from the new `GET /api/clinic-sessions`.
- Send `session_id` to the token grid, running token and booking APIs.
- Allow booking only when `can_book` is true. Future dates can no longer be booked.
- In my tokens, expect `status: "booked"` instead of `accepted` / `pending`.
- Handle errors by `code`, not by message or status 400 (see section 5).

### Rules

- Tokens can be booked only for today, and only while the session is open.
- A patient can hold one token per day with a doctor at a clinic. After cancelling, they can book again.
- `max_tokens` applies to each session separately. Hours and `max_tokens` are the same for all doctors of the clinic.
- The server decides what "today" is and which session is open. Do not use the phone's clock.
- Dates are `YYYY-MM-DD`. Times in session fields are `HH:mm` (24-hour), in the clinic's timezone.

## 2. New API: session tabs

`GET /api/clinic-sessions?clinic_id=12&doctor_id=45&day=wed`

`day` is `mon`, `tue`, `wed`, `thu`, `fri`, `sat` or `sun`.

```json
{
  "success": true,
  "message": "success",
  "data": {
    "clinic_id": 12,
    "doctor_id": 45,
    "day": "wed",
    "timezone": "Asia/Kolkata",
    "server_time": "2026-12-23T10:30:00+05:30",
    "sessions": [
      {"session_id": 801, "session_number": 1, "start_time": "09:00", "end_time": "14:00", "status": "open", "can_book": true},
      {"session_id": 802, "session_number": 2, "start_time": "16:00", "end_time": "21:00", "status": "upcoming", "can_book": false}
    ]
  }
}
```

| `status` | Meaning |
|---|---|
| `upcoming` | Today, not started yet |
| `open` | Running now |
| `closed` | Ended for today |
| `inactive` | The requested day is not today |

- A day off returns `"sessions": []`.
- `can_book` is true only when the session is open **and** has a free token. A full session stays `open`, so its running token still moves.
- `session_number` is for display only. Always send `session_id`.
- Reload when the screen opens or resumes, at the next `start_time` / `end_time`, and when the day changes. Compare with `server_time`.

## 3. Token grid and running token

Add `session_id` to the request. The response now includes `date` and `session_id`.

| API | Returns |
|---|---|
| `GET /api/clinic-available-tokens?clinic_id&doctor_id&session_id` | `available_tokens`, `total_tokens`, `booked_count`, `available_count`. The list is empty if the session is not open or is full |
| `GET /api/clinic-running-token?clinic_id&doctor_id&session_id` | `running_token` of that session, 0 until the first call |
| `GET /api/clinic-tokens?clinic_id&doctor_id&session_id` | Every token with `status` (`booked` / `available`) and `is_mine` |

```json
{
  "success": true,
  "message": "success",
  "data": {
    "clinic_id": 12,
    "doctor_id": 45,
    "date": "2026-12-23",
    "session_id": 801,
    "is_holiday": false,
    "max_tokens": 10,
    "total_tokens": 10,
    "booked_count": 5,
    "available_count": 5,
    "available_tokens": [5, 6, 8, 9, 10]
  }
}
```

`max_tokens` is `null` when the clinic has no limit. Use `total_tokens` to draw the grid.

## 4. Booking and other patient APIs

### Book a token: `POST /api/patient/send-request-clinic`

```json
{"clinic_id": 12, "doctor_id": 45, "session_id": 801, "token_no": 5, "name": "Asha Patel"}
```

`name` is optional. The main fields in the response:

```json
{
  "success": true,
  "message": "Token booked",
  "data": {
    "appointment": {
      "id": 9501,
      "clinic_id": 12,
      "doctor_id": 45,
      "name": "Asha Patel",
      "date": "2026-12-23",
      "token_no": 5,
      "status": "booked",
      "session_id": 801,
      "session_number": 1,
      "session_start_time": "09:00",
      "session_end_time": "14:00",
      "created_at": "2026-12-23T10:31:00+05:30"
    },
    "token_url": "https://app.noraya.in/clinic/12/doctor/45/token/5?session=801&date=2026-12-23"
  }
}
```

Handle these errors: `SESSION_CLOSED`, `TOKEN_ALREADY_BOOKED`, `ALREADY_BOOKED` (`data.appointment_id` is the existing booking), `STALE_DATE`, `INVALID_SESSION`, `INVALID_TOKEN`.

### Other patient APIs

| API | Change |
|---|---|
| `GET /api/patient/my-clinic-tokens` | Adds `session_id`, `session_number`, `session_start_time`, `session_end_time`. `running_token` is that session's. `status` is always `booked`. The four session fields can be `null` for bookings made before this release |
| `POST /api/patient/cancel-appointment-clinic` | Same request. Response adds `session_id` |
| `POST /api/patient/clinics` | Each clinic adds `image`, `address`, `timezone`, `clinic_time` and `doctors` (`doctor_id`, `full_name`, `sessions`) |
| `GET /api/patient/clinic-info` | Adds `clinic.timezone`. Sessions in `timings` and `weekly_timings` add `session_id` and `session_number`. Doctors add `doctor_id` and `sessions` |

`clinic_time` (`"9 AM – 2 PM"`) and `doctors[].sessions` (`"09:00 - 14:00"`) are today's hours as display text. Use `clinic-sessions` for booking.

## 5. Errors

All errors of these APIs have this format. `data.error` is kept for older app versions.

```json
{
  "success": false,
  "code": "SESSION_CLOSED",
  "message": "This session has ended for today.",
  "data": {"error": "This session has ended for today."}
}
```

Many of these used to be status 400. Check `code`; `message` can be shown to the user.

| Status | `code` | What the app should do |
|---|---|---|
| 400 | `INVALID_REQUEST` | A field is missing or wrong, or the record was not found. Show the message |
| 401 | `UNAUTHENTICATED` | Log in again |
| 403 | `FORBIDDEN` | Not allowed for this account. Show the message |
| 409 | `SESSION_CLOSED` | Reload the session tabs |
| 409 | `STALE_DATE` | The day has changed. Reload the screen |
| 409 | `TOKEN_ALREADY_BOOKED` | Reload the token grid and let the user pick again |
| 409 | `ALREADY_BOOKED` | Show the existing booking |
| 422 | `INVALID_DAY` | Wrong `day` value |
| 422 | `INVALID_SESSION` | The session is not on that day's schedule, or the clinic/doctor is wrong. Reload the tabs |
| 422 | `INVALID_TOKEN` | Token number is out of range |

`INVALID_REQUEST` and `INVALID_TOKEN` are additions to the codes in the original handoff file.

## 6. App versions already installed

- If `session_id` is not sent, the server uses the session that is open right now. Booking fails with `SESSION_CLOSED` if none is open.
- This fallback is temporary. New versions must always send `session_id`.
