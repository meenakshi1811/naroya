@php
    $doctorName = $doctor ? 'Dr. ' . trim($doctor->name . ' ' . ($doctor->surname ?? '')) : null;
    $pad = fn (int $number) => str_pad((string) $number, 2, '0', STR_PAD_LEFT);
    $mine = $status['my_token'] ?? null;
    // Same logo and Play Store link as the affiliate referral page.
    $googlePlayUrl = config('app.patient_google_play_url');

    // The ticket's look and wording for a token state; mineView() in the script below matches it.
    $mineView = function (array $mine): array {
        return match ($mine['state']) {
            'serving' => ['serving', "It's your turn", 'Please go in to see the doctor.'],
            'passed' => ['passed', 'Your turn has passed', 'Please speak to the clinic reception.'],
            'not_booked' => ['not_booked', 'Not booked for today', 'Check the link with the clinic, or book in the Noraya app.'],
            default => $mine['ahead'] === 0
                ? ['next', "You're next", 'Please be at the clinic, ready to go in.']
                : ['waiting', $mine['ahead'] . ($mine['ahead'] === 1 ? ' patient' : ' patients') . ' ahead of you', 'Stay close by. This page updates by itself.'],
        };
    };
    // How far the queue has come towards the patient's token (shown while waiting).
    $mineProgress = fn (array $mine, int $running) => $running > 0 && $mine['token_no'] > 0
        ? max(6, min(100, (int) round($running / $mine['token_no'] * 100)))
        : 6;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <link rel="icon" type="image/svg+xml" href="{{ asset('assets/img/patient-favicon.svg') }}">
    <link rel="alternate icon" type="image/png" href="{{ asset('assets/img/patient-logo.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('assets/img/patient-logo.png') }}">
    <title>{{ $mine ? 'Token ' . $pad($mine['token_no']) . ' · ' : '' }}{{ $clinic->name }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #f3f7f3;
            --card: #ffffff;
            --ink: #14231a;
            --muted: #6b7a70;
            --border: #e3ebe4;
            --green: #109014;
            --green-ink: #0f7f13;
            --green-soft: #eaf6ea;
            --orange: #e8710a;
            --orange-soft: #fff2e6;
            --orange-line: #fbd9b8;
            --blue: #1d5fd1;
            --blue-soft: #eef4ff;
            --blue-line: #c9dafa;
            --red: #c2410c;
        }

        * { box-sizing: border-box; }

        html, body { margin: 0; }

        body {
            background: var(--bg);
            color: var(--ink);
            font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .page { max-width: 480px; margin: 0 auto; padding: 18px 16px 28px; }

        .brand-bar { display: flex; align-items: center; gap: 10px; margin: 0 0 18px; }
        .brand-bar img { width: 40px; height: 40px; border-radius: 10px; }
        .brand-bar span { font-size: 1.25rem; font-weight: 800; color: var(--green-ink); letter-spacing: -0.01em; }

        .date { font-size: 1.5rem; font-weight: 800; letter-spacing: -0.01em; margin: 0; }
        .date-sub { color: var(--muted); font-size: 0.9rem; margin: 2px 0 16px; }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 14px 16px;
            margin-bottom: 12px;
            box-shadow: 0 1px 2px rgba(20, 35, 26, 0.04);
        }

        .row { display: flex; align-items: center; gap: 12px; }

        .icon {
            flex: none;
            width: 36px;
            height: 36px;
            border-radius: 10px;
            display: grid;
            place-items: center;
            background: var(--green-soft);
            color: var(--green);
        }

        .icon svg { width: 20px; height: 20px; }

        .title { font-weight: 700; font-size: 1rem; margin: 0; line-height: 1.3; }
        .sub { color: var(--muted); font-size: 0.88rem; margin: 2px 0 0; }

        .tile {
            border-radius: 16px;
            padding: 16px 18px;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .tile-label { display: flex; align-items: center; gap: 10px; font-weight: 600; }
        .tile-label svg { width: 22px; height: 22px; flex: none; }
        .tile-number { font-size: 2.3rem; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1; }
        .tile-number.is-idle { font-size: 1rem; font-weight: 600; }

        .serving { background: var(--orange-soft); border: 1px solid var(--orange-line); color: var(--orange); }

        /* "Your token": a ticket whose colours follow the token's state. */
        .ticket {
            --accent: var(--blue);
            --accent-soft: var(--blue-soft);
            position: relative;
            margin: 4px 0 12px;
            border-radius: 20px;
            background: var(--card);
            box-shadow: 0 1px 2px rgba(20, 35, 26, 0.05), 0 8px 24px rgba(20, 35, 26, 0.07);
        }

        .ticket.is-next { --accent: var(--orange); --accent-soft: var(--orange-soft); }
        .ticket.is-serving { --accent: var(--green-ink); --accent-soft: var(--green-soft); box-shadow: 0 0 0 2px var(--green), 0 10px 28px rgba(16, 144, 20, 0.18); }
        .ticket.is-passed { --accent: #6b7280; --accent-soft: #f1f3f2; }
        .ticket.is-not_booked { --accent: var(--red); --accent-soft: #fdeeea; }

        .ticket-top {
            background: var(--accent-soft);
            border-radius: 20px 20px 0 0;
            padding: 16px 18px 18px;
            text-align: center;
            color: var(--accent);
        }

        .ticket-label { display: inline-flex; align-items: center; gap: 6px; font-size: 0.75rem; font-weight: 700; letter-spacing: 0.12em; text-transform: uppercase; }
        .ticket-label svg { width: 16px; height: 16px; }
        .ticket-number { display: block; font-size: 3.6rem; font-weight: 800; line-height: 1.05; margin-top: 4px; font-variant-numeric: tabular-nums; letter-spacing: -0.02em; }
        .ticket.is-passed .ticket-number, .ticket.is-not_booked .ticket-number { opacity: 0.55; }

        /* Perforation with a notch cut out on each side. */
        .ticket-cut { position: relative; height: 0; border-top: 2px dashed var(--border); margin: 0 18px; }
        .ticket-cut::before, .ticket-cut::after {
            content: '';
            position: absolute;
            top: -11px;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: var(--bg);
        }
        .ticket-cut::before { left: -29px; }
        .ticket-cut::after { right: -29px; }

        .ticket-bottom { padding: 16px 18px 18px; }
        .ticket-status { display: flex; align-items: center; gap: 12px; }

        .ticket-icon {
            flex: none;
            width: 42px;
            height: 42px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            background: var(--accent-soft);
            color: var(--accent);
        }

        .ticket-icon svg { width: 22px; height: 22px; display: none; }
        .ticket.is-waiting .icon-waiting, .ticket.is-next .icon-next, .ticket.is-serving .icon-serving,
        .ticket.is-passed .icon-passed, .ticket.is-not_booked .icon-not_booked { display: block; }
        .ticket.is-serving .ticket-icon { animation: pulse 1.6s ease-out infinite; }

        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(16, 144, 20, 0.35); }
            100% { box-shadow: 0 0 0 12px rgba(16, 144, 20, 0); }
        }

        @media (prefers-reduced-motion: reduce) {
            .ticket.is-serving .ticket-icon { animation: none; }
        }

        .ticket-title { margin: 0; font-size: 1.05rem; font-weight: 700; color: var(--ink); line-height: 1.3; }
        .ticket.is-serving .ticket-title, .ticket.is-not_booked .ticket-title { color: var(--accent); }
        .ticket-hint { margin: 2px 0 0; font-size: 0.86rem; color: var(--muted); line-height: 1.4; }

        .ticket-progress { margin-top: 14px; display: none; }
        .ticket.is-waiting .ticket-progress, .ticket.is-next .ticket-progress { display: block; }
        .progress-track { height: 8px; border-radius: 999px; background: #edf1ee; overflow: hidden; }
        .progress-fill { height: 100%; border-radius: inherit; background: var(--accent); transition: width 0.6s ease; }
        .progress-ends { display: flex; justify-content: space-between; margin-top: 6px; font-size: 0.78rem; color: var(--muted); font-variant-numeric: tabular-nums; }
        .progress-ends strong { color: var(--ink); font-weight: 700; }

        .section-title { font-weight: 700; font-size: 1rem; margin: 4px 0 10px; }

        .doctor-link { display: flex; align-items: center; justify-content: space-between; gap: 12px; text-decoration: none; color: var(--ink); margin-bottom: 10px; }
        .doctor-link svg { width: 20px; height: 20px; flex: none; color: var(--green); }
        .doctor-link:hover, .doctor-link:focus-visible { border-color: var(--green); }

        .empty { text-align: center; color: var(--muted); padding: 28px 12px; }

        .foot { margin-top: 18px; text-align: center; color: var(--muted); font-size: 0.78rem; line-height: 1.6; }
        .live { display: inline-flex; align-items: center; gap: 6px; }
        .dot { width: 7px; height: 7px; border-radius: 50%; background: var(--green); }
        .foot.is-offline .dot { background: var(--orange); }
        .download { margin-top: 22px; text-align: center; }
        .download p { margin: 0 0 8px; color: var(--muted); font-size: 0.9rem; }
        .google-play-link { display: inline-block; line-height: 0; transition: transform 0.15s ease, opacity 0.15s ease; }
        .google-play-link:hover { transform: translateY(-1px); opacity: 0.92; }
        .google-play-link img { height: 56px; width: auto; }

        /* Laptops and desktops: a centred page instead of a stretched phone column. */
        @media (min-width: 900px) {
            body { min-height: 100vh; display: flex; align-items: center; }
            .page { width: 100%; max-width: 620px; padding: 40px 24px; }
            .date { font-size: 1.9rem; }

            .page.has-ticket {
                max-width: 1000px;
                display: grid;
                grid-template-columns: 1fr 1fr;
                grid-template-rows: auto auto 1fr auto;
                grid-template-areas:
                    "brand    date"
                    "clinic   ticket"
                    "serving  ticket"
                    "foot     download";
                column-gap: 28px;
                align-items: start;
            }

            .has-ticket .brand-bar { grid-area: brand; margin: 0 0 28px; align-self: center; }
            .has-ticket .date-block { grid-area: date; text-align: right; margin: 0 0 28px; align-self: center; }
            .has-ticket .date-sub { margin: 2px 0 0; }
            .has-ticket .clinic-card { grid-area: clinic; margin: 0 0 16px; padding: 20px 22px; }
            .has-ticket .clinic-card .title { font-size: 1.2rem; }
            .has-ticket .clinic-card .sub { font-size: 0.95rem; }

            /* "Now serving" fills the rest of the left column, level with the ticket. */
            .has-ticket .serving {
                grid-area: serving;
                align-self: stretch;
                flex-direction: column;
                align-items: flex-start;
                justify-content: space-between;
                margin: 0;
                padding: 22px 24px;
                min-height: 180px;
            }
            .has-ticket .serving .tile-label { font-size: 1.1rem; }
            .has-ticket .serving .tile-number { font-size: 5rem; align-self: flex-end; }
            .has-ticket .serving .tile-number.is-idle { font-size: 1.6rem; }

            .has-ticket .ticket { grid-area: ticket; align-self: stretch; display: flex; flex-direction: column; margin: 0; }
            .has-ticket .ticket-top { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 26px 24px; }
            .has-ticket .ticket-number { font-size: 5.5rem; }
            .has-ticket .ticket-bottom { padding: 20px 24px 22px; }
            .has-ticket .ticket-title { font-size: 1.15rem; }

            .has-ticket .foot { grid-area: foot; text-align: left; margin: 28px 0 0; align-self: center; font-size: 0.85rem; }
            .has-ticket .download {
                grid-area: download;
                display: flex;
                align-items: center;
                justify-content: flex-end;
                gap: 16px;
                margin: 28px 0 0;
                text-align: right;
            }
            .has-ticket .download p { margin: 0; max-width: 270px; }
        }
    </style>
</head>
<body>
<main class="page {{ $mine ? 'has-ticket' : '' }}">
    <header class="brand-bar">
        <img src="{{ asset('assets/img/patient-logo.png') }}" alt="" width="40" height="40">
        <span>Noraya</span>
    </header>

    <div class="date-block">
        <h1 class="date">{{ $date->format('l, j M Y') }}</h1>
        <p class="date-sub">Today's appointments</p>
    </div>

    <section class="card clinic-card">
        <div class="row">
            <span class="icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M12 8v8M8 12h8"/></svg>
            </span>
            <div>
                <p class="title">{{ $clinic->name }}</p>
                @if($doctorName)
                    <p class="sub">{{ $doctorName }}{{ $doctor->categoryRel?->title ? ' · ' . $doctor->categoryRel->title : '' }}</p>
                    <p class="sub">{{ $session ? 'Session: ' . $session->label() : 'Closed today' }}</p>
                @endif
            </div>
        </div>
    </section>

    @if(! $status && $doctors->isNotEmpty())
        {{-- The clinic link (/clinic/{id}) of a clinic with several doctors: pick whose queue to see. --}}
        <h2 class="section-title">Choose your doctor</h2>
        <nav aria-label="Choose doctor">
            @foreach($doctors as $listDoctor)
                <a class="card doctor-link" href="{{ route('public.clinic.doctor', ['clinic' => $clinic->id, 'doctor' => $listDoctor->id]) }}">
                    <span>
                        <span class="title">Dr. {{ trim($listDoctor->name . ' ' . ($listDoctor->surname ?? '')) }}</span>
                        @if($listDoctor->categoryRel?->title)
                            <span class="sub" style="display: block;">{{ $listDoctor->categoryRel->title }}</span>
                        @endif
                    </span>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            @endforeach
        </nav>
    @elseif(! $status)
        <section class="card empty">No doctors are taking tokens at this clinic yet.</section>
    @else
        <section class="tile serving" aria-live="polite">
            <span class="tile-label">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="2"/><path d="M8.5 8.5a5 5 0 0 0 0 7M15.5 8.5a5 5 0 0 1 0 7M5.6 5.6a9 9 0 0 0 0 12.8M18.4 5.6a9 9 0 0 1 0 12.8"/></svg>
                Now serving
            </span>
            <span class="tile-number {{ $status['running_token'] === 0 ? 'is-idle' : '' }}" id="servingNumber">
                {{ $status['running_token'] === 0 ? 'Not started' : $pad($status['running_token']) }}
            </span>
        </section>

        @if($mine)
            @php [$mineKey, $mineTitle, $mineHint] = $mineView($mine); @endphp
            <section class="ticket is-{{ $mineKey }}" id="ticket" aria-live="polite">
                <div class="ticket-top">
                    <span class="ticket-label">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 8a2 2 0 0 0 2-2h12a2 2 0 0 0 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 0-2 2H6a2 2 0 0 0-2-2v-2a2 2 0 0 0 0-4z"/><path d="M10 6v12" stroke-dasharray="2 2.5"/></svg>
                        Your token
                    </span>
                    <span class="ticket-number">{{ $pad($mine['token_no']) }}</span>
                </div>
                <div class="ticket-cut" aria-hidden="true"></div>
                <div class="ticket-bottom">
                    <div class="ticket-status">
                        <span class="ticket-icon" aria-hidden="true">
                            <svg class="icon-waiting" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 3h10M7 21h10M8 3c0 5 8 5 8 9s-8 4-8 9M16 3c0 5-8 5-8 9s8 4 8 9"/></svg>
                            <svg class="icon-next" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>
                            <svg class="icon-serving" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 10"/></svg>
                            <svg class="icon-passed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v4h4M12 8v4l3 2"/></svg>
                            <svg class="icon-not_booked" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.5h.01"/></svg>
                        </span>
                        <div>
                            <p class="ticket-title" id="ticketTitle">{{ $mineTitle }}</p>
                            <p class="ticket-hint" id="ticketHint">{{ $mineHint }}</p>
                        </div>
                    </div>
                    <div class="ticket-progress" aria-hidden="true">
                        <div class="progress-track"><div class="progress-fill" id="progressFill" style="width: {{ $mineProgress($mine, $status['running_token']) }}%"></div></div>
                        <div class="progress-ends">
                            <span>Now <strong id="progressNow">{{ $status['running_token'] === 0 ? '--' : $pad($status['running_token']) }}</strong></span>
                            <span>You <strong>{{ $pad($mine['token_no']) }}</strong></span>
                        </div>
                    </div>
                </div>
            </section>
        @endif

        <p class="foot" id="foot">
            <span class="live"><i class="dot"></i> <span id="liveText">Updates automatically · {{ $status['updated_at'] }}</span></span>
        </p>
    @endif

    @if(! empty($googlePlayUrl))
        <section class="download">
            <p>Download the Noraya patient app to book and track your tokens.</p>
            <a href="{{ $googlePlayUrl }}" class="google-play-link" target="_blank" rel="noopener noreferrer">
                <img src="https://play.google.com/intl/en_us/badges/static/images/badges/en_badge_web_generic.png" alt="Get it on Google Play">
            </a>
        </section>
    @endif
</main>

@if($status)
<script>
    (function () {
        var url = @json($boardUrl);
        var today = @json($status['date']);
        var session = @json($status['session_id']);
        var serving = document.getElementById('servingNumber');
        var ticket = document.getElementById('ticket');
        var foot = document.getElementById('foot');
        var liveText = document.getElementById('liveText');
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };

        // Matches $mineView in the page's PHP.
        function mineView(mine) {
            switch (mine.state) {
                case 'serving': return ['serving', "It's your turn", 'Please go in to see the doctor.'];
                case 'passed': return ['passed', 'Your turn has passed', 'Please speak to the clinic reception.'];
                case 'not_booked': return ['not_booked', 'Not booked for today', 'Check the link with the clinic, or book in the Noraya app.'];
                default:
                    return mine.ahead === 0
                        ? ['next', "You're next", 'Please be at the clinic, ready to go in.']
                        : ['waiting', mine.ahead + (mine.ahead === 1 ? ' patient' : ' patients') + ' ahead of you', 'Stay close by. This page updates by itself.'];
            }
        }

        function render(status) {
            // A new day or session: reload so the date and hours are right too.
            if (status.date !== today || status.session_id !== session) {
                window.location.reload();
                return;
            }

            serving.textContent = status.running_token === 0 ? 'Not started' : pad(status.running_token);
            serving.classList.toggle('is-idle', status.running_token === 0);

            if (ticket && status.my_token) {
                var mine = status.my_token;
                var view = mineView(mine);
                var running = status.running_token;
                ticket.className = 'ticket is-' + view[0];
                document.getElementById('ticketTitle').textContent = view[1];
                document.getElementById('ticketHint').textContent = view[2];
                document.getElementById('progressNow').textContent = running === 0 ? '--' : pad(running);
                document.getElementById('progressFill').style.width =
                    (running > 0 ? Math.max(6, Math.min(100, Math.round(running / mine.token_no * 100))) : 6) + '%';
            }

            foot.classList.remove('is-offline');
            liveText.textContent = 'Updates automatically · ' + status.updated_at;
        }

        function refresh() {
            if (document.hidden) {
                return;
            }

            fetch(url, { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
                .then(function (response) {
                    if (!response.ok) { throw new Error(response.status); }
                    return response.json();
                })
                .then(render)
                .catch(function () {
                    foot.classList.add('is-offline');
                    liveText.textContent = 'Reconnecting…';
                });
        }

        setInterval(refresh, 10000);
        document.addEventListener('visibilitychange', refresh);
    })();
</script>
@endif
</body>
</html>
