@php
    $doctorName = $doctor ? 'Dr. ' . trim($doctor->name . ' ' . ($doctor->surname ?? '')) : null;
    $pad = fn (int $number) => str_pad((string) $number, 2, '0', STR_PAD_LEFT);
    $mine = $status['my_token'] ?? null;
    // Same logo and Play Store link as the affiliate referral page.
    $googlePlayUrl = config('app.patient_google_play_url');

    // Same wording as the script below uses on refresh.
    $mineText = function (?array $mine): string {
        if (! $mine) {
            return '';
        }

        return match ($mine['state']) {
            'serving' => "It's your turn now. Please go in.",
            'passed' => 'Your turn has passed. Please check with the clinic.',
            'not_booked' => "This token isn't booked for today.",
            default => $mine['ahead'] === 0
                ? "You're next. Please be at the clinic."
                : $mine['ahead'] . ($mine['ahead'] === 1 ? ' patient' : ' patients') . ' ahead of you',
        };
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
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

        .mine { background: var(--blue-soft); border: 1px solid var(--blue-line); color: var(--blue); flex-wrap: wrap; }
        .mine-status { flex-basis: 100%; margin: 2px 0 0; font-size: 0.92rem; font-weight: 600; color: var(--ink); }
        .mine.is-serving { background: var(--green-soft); border-color: var(--green); color: var(--green-ink); }
        .mine.is-serving .mine-status { color: var(--green-ink); }
        .mine.is-passed .mine-status, .mine.is-not_booked .mine-status { color: var(--red); }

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
    </style>
</head>
<body>
<main class="page">
    <header class="brand-bar">
        <img src="{{ asset('assets/img/patient-logo.png') }}" alt="" width="40" height="40">
        <span>Noraya</span>
    </header>

    <h1 class="date">{{ $date->format('l, j M Y') }}</h1>
    <p class="date-sub">Today's appointments</p>

    <section class="card">
        <div class="row">
            <span class="icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M12 8v8M8 12h8"/></svg>
            </span>
            <div>
                <p class="title">{{ $clinic->name }}</p>
                @if($doctorName)
                    <p class="sub">{{ $doctorName }}{{ $doctor->categoryRel?->title ? ' · ' . $doctor->categoryRel->title : '' }}</p>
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
            <section class="tile mine is-{{ $mine['state'] }}" id="mineTile" aria-live="polite">
                <span class="tile-label">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 8a2 2 0 0 0 2-2h12a2 2 0 0 0 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 0-2 2H6a2 2 0 0 0-2-2v-2a2 2 0 0 0 0-4z"/><path d="M10 6v12" stroke-dasharray="2 2.5"/></svg>
                    Your token
                </span>
                <span class="tile-number">{{ $pad($mine['token_no']) }}</span>
                <p class="mine-status" id="mineStatus">{{ $mineText($mine) }}</p>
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
        var serving = document.getElementById('servingNumber');
        var mineTile = document.getElementById('mineTile');
        var mineStatus = document.getElementById('mineStatus');
        var foot = document.getElementById('foot');
        var liveText = document.getElementById('liveText');
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };

        function mineText(mine) {
            switch (mine.state) {
                case 'serving': return "It's your turn now. Please go in.";
                case 'passed': return 'Your turn has passed. Please check with the clinic.';
                case 'not_booked': return "This token isn't booked for today.";
                default:
                    return mine.ahead === 0
                        ? "You're next. Please be at the clinic."
                        : mine.ahead + (mine.ahead === 1 ? ' patient' : ' patients') + ' ahead of you';
            }
        }

        function render(status) {
            // A new day: reload so the date is right too.
            if (status.date !== today) {
                window.location.reload();
                return;
            }

            serving.textContent = status.running_token === 0 ? 'Not started' : pad(status.running_token);
            serving.classList.toggle('is-idle', status.running_token === 0);

            if (mineTile && status.my_token) {
                mineTile.className = 'tile mine is-' + status.my_token.state;
                mineStatus.textContent = mineText(status.my_token);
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
