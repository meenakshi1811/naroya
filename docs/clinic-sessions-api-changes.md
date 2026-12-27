# Clinic sessions and tokens: API changes

For the Flutter developers of the patient app and the doctor app.

- **Branch:** `feature/clinic-sessions`. Check with the backend team that it is deployed before testing against a server.
- **Postman:** `postman/Noraya-Clinic-Sessions-Tokens.postman_collection.json` (sessions and tokens) and `postman/Noraya-Clinic-Subscription.postman_collection.json` (sign-up and clinic update). Both have example responses.

## 1. What changed

A clinic now has up to 2 sessions per weekday, for example Wednesday 09:00-14:00 and 16:00-21:00. Each session has a `session_id` that is the same every week.

**One queue = clinic + doctor + date + session.** Each queue has its own tokens and its own running token. Token 5 of the morning is not token 5 of the evening.

### What to change in the apps

| App | Change |
|---|---|
| Both | Load the time tabs from the new `GET /api/clinic-sessions` |
| Both | Send `session_id` to the token grid, running token and booking APIs |
| Both | Handle errors by `code`, not by message or status 400 (see section 6) |
| Patient | Expect `status: "booked"` in my tokens, instead of `accepted` / `pending` |
| Patient | Allow booking only when `can_book` is true. Future dates can no longer be booked |
| Doctor | Send `session_id` **and** `date` to clear a queue. Without them the request is refused |
| Doctor | Send `expected_running_token` with + / - |
| Doctor | In clinic update, send `session_id` for each session you keep, and an empty value for a day off |

### Rules

- Tokens can be booked only for today, and only while the session is open.
- A patient can hold one token per day with a doctor at a clinic. After cancelling, they can book again.
- `max_tokens` applies to each session separately. Hours and `max_tokens` are the same for all doctors of the clinic.
- The server decides what "today" is and which session is open. Do not use the phone's clock.
- Dates are `YYYY-MM-DD`. Times in session fields are `HH:mm` (24-hour), in the clinic's timezone.

## 2. New API: session tabs

`GET /api/clinic-sessions?clinic_id=12&doctor_id=45&day=wed`

Works with a patient token or a doctor/employee token. `day` is `mon`, `tue`, `wed`, `thu`, `fri`, `sat` or `sun`.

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

## 3. Shared APIs: token grid and running token

All accept a patient or a doctor/employee token. Add `session_id` to the request. The response now includes `date` and `session_id`.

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

## 4. Patient app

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

## 5. Doctor app

An employee of a clinic with more than one doctor must send `doctor_id`.

### Move the running token: `POST /api/doctor/clinic-token/update`

```json
{"clinic_id": 12, "doctor_id": 45, "session_id": 801, "value": 4, "expected_running_token": 3}
```

- `value` is the new token. `expected_running_token` is the one on screen now.
- It moves one step at a time, only while the session is open.
- If another staff member already moved it, you get 409 `STALE_COUNTER`. Show `data.running_token` and let the user tap again.

```json
{
  "success": false,
  "code": "STALE_COUNTER",
  "message": "The running token has changed to 4. Please refresh.",
  "data": {"error": "The running token has changed to 4. Please refresh.", "session_id": 801, "running_token": 4}
}
```

### Clear a session: `POST /api/doctor/clinic-token/clear`

```json
{"clinic_id": 12, "doctor_id": 45, "session_id": 801, "date": "2026-12-23"}
```

- `session_id` and `date` are both **required**, and `date` must be today. There is no whole-day clear.
- It cancels every booking of that doctor in that session and resets the running token to 0. Patients still waiting get a push notification. Show a confirmation first.
- The response has `cleared_count`.

### Book a walk-in: `POST /api/doctor/clinic-token/book`

```json
{"clinic_id": 12, "doctor_id": 45, "session_id": 801, "token_no": 5, "name": "Asha Patel", "mobile": "9000000000", "date": "2026-12-23"}
```

- `date` is the day shown on screen. If it is no longer today, you get 409 `STALE_DATE`.
- The response adds an `appointment` object like the patient booking. The old top-level fields, `token_url` and `whatsapp_url` are still there.

### Patient list: `GET /api/doctor/clinic-patients`

Parameters: `clinic_id`, `doctor_id`, `date`, and optional `session_id`.

| | With `session_id` | Without `session_id` |
|---|---|---|
| `patients` | That session | Whole day; group by `session_id` |
| Counts | That session | Whole day |
| `running_token` | That session's | Always 0; do not show it as the live counter |

The response adds `session_id` and `sessions`. Each patient adds `session_id`, `session_number`, `session_start_time` and `session_end_time`.

### Clinic hours: sign-up and update

`POST /api/clinic/signup/clinic` and `POST /api/clinic/update` (multipart). Maximum 2 sessions per day (it was 3).

```text
timings[monday]=                          (empty = day off)
timings[wednesday][0][session_id]=43      (existing session: send its ID)
timings[wednesday][0][start]=09:00
timings[wednesday][0][end]=13:00
timings[wednesday][1][start]=16:00        (no session_id = new session)
timings[wednesday][1][end]=20:00
```

In **update**:

- A day you do not send stays as it is. **This is important for days off: send the day empty.**
- A day you send replaces all sessions of that day, so include the ones you want to keep.
- Get the IDs from `GET /api/clinic/details`.
- 409 `SESSION_HAS_BOOKINGS` means patients hold tokens in a session you are removing, shortening or moving, or above the new `max_tokens`. Those tokens must be cancelled or cleared first.
- If there is an error, nothing is saved.

In **sign-up**, a day you do not send is a day off.

`GET /api/clinic/details` and both responses above return all 7 days, with IDs:

```json
{
  "day": "wednesday",
  "is_holiday": false,
  "sessions": [
    {"session_id": 43, "session_number": 1, "start": "09:00", "end": "13:00"},
    {"session_id": 44, "session_number": 2, "start": "16:00", "end": "20:00"}
  ],
  "label": "9 AM – 1 PM, 4 PM – 8 PM"
}
```

Here the time fields are `start` / `end`. In `clinic-sessions` they are `start_time` / `end_time`.

### Other doctor APIs

| API | Change |
|---|---|
| `GET /api/my-clinic` | Adds `timezone`, and session IDs in the hours. Now also works while the clinic is temporarily closed (`status: 0`) |
| `GET /api/my-clinic/doctors` | Adds `doctor_id` (same value as `id`) |
| `POST /api/doctor/clinic-patients/attendance` | Same request. Response adds `session_id`; counts are for that session |
| `POST /api/doctor/clinic-token/cancel` | Same request. Response adds `session_id` and `status: "cancelled"` |

## 6. Errors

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
| 403 | `FORBIDDEN` | Not this user's clinic or doctor, or the account is not approved. Show the message |
| 403 | `subscription_inactive` | Doctor app: open the subscription screen (unchanged) |
| 409 | `SESSION_CLOSED` | Reload the session tabs |
| 409 | `STALE_DATE` | The day has changed. Reload the screen |
| 409 | `TOKEN_ALREADY_BOOKED` | Reload the token grid and let the user pick again |
| 409 | `ALREADY_BOOKED` | Show the existing booking |
| 409 | `STALE_COUNTER` | Show `data.running_token` |
| 409 | `SESSION_HAS_BOOKINGS` | Show the message; tokens must be cancelled or cleared first |
| 422 | `INVALID_DAY` | Wrong `day` value |
| 422 | `INVALID_TIME` | Wrong clinic hours. Show the message |
| 422 | `INVALID_SESSION` | The session is not on that day's schedule, or the clinic/doctor is wrong. Reload the tabs |
| 422 | `INVALID_TOKEN` | Token number is out of range |
| 422 | `INVALID_VALUE` | Running token value is not allowed |

`INVALID_REQUEST`, `INVALID_TOKEN` and `INVALID_VALUE` are additions to the codes in the original handoff files.

## 7. App versions already installed

- If `session_id` is not sent, the server uses the session that is open right now. Booking fails with `SESSION_CLOSED` if none is open.
- **Clearing a queue does not work** in the current doctor app, because it does not send `session_id`.
- **Setting a single day off does not work** in the current doctor app if it only leaves that day out of the update.
- This fallback is temporary. New versions must always send `session_id`.
