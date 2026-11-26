@php
    $doctorName = $doctor ? 'Dr. ' . trim($doctor->name . ' ' . ($doctor->surname ?? '')) : null;
    $pad = fn (int $number) => str_pad((string) $number, 2, '0', STR_PAD_LEFT);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $clinic->name }}{{ $doctorName ? ' · ' . $doctorName : '' }} · Tokens</title>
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
            --green-line: #cfe8d1;
            --gray-soft: #eceeed;
            --gray-ink: #8a948d;
            --orange: #e8710a;
            --orange-soft: #fff2e6;
            --orange-line: #fbd9b8;
        }

        * { box-sizing: border-box; }

        html, body { margin: 0; }

        body {
            background: var(--bg);
            color: var(--ink);
            font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .page {
            max-width: 560px;
            margin: 0 auto;
            padding: 20px 16px 28px;
        }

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

        .row { display: flex; align-items: flex-start; gap: 12px; }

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

        .icon-plain { background: none; width: 24px; height: 24px; margin-top: 1px; }

        .title { font-weight: 700; font-size: 1rem; margin: 0; line-height: 1.3; }
        .sub { color: var(--muted); font-size: 0.88rem; margin: 2px 0 0; }

        .timings { list-style: none; padding: 0; margin: 6px 0 0; color: var(--muted); font-size: 0.9rem; line-height: 1.6; }

        .doctors {
            display: flex;
            gap: 8px;
            overflow-x: auto;
            padding-bottom: 2px;
            margin: 0 0 12px;
            scrollbar-width: none;
        }

        .doctors::-webkit-scrollbar { display: none; }

        .chip {
            flex: none;
            text-decoration: none;
            color: var(--ink);
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 8px 14px;
            font-size: 0.88rem;
            font-weight: 600;
            white-space: nowrap;
        }

        .chip.is-active { background: var(--green); border-color: var(--green); color: #fff; }

        .serving {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--orange-soft);
            border: 1px solid var(--orange-line);
            border-radius: 16px;
            padding: 14px 18px;
            margin-bottom: 16px;
            color: var(--orange);
        }

        .serving-label { display: flex; align-items: center; gap: 10px; font-weight: 600; }
        .serving-label svg { width: 22px; height: 22px; }
        .serving-number { font-size: 2.1rem; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1; }
        .serving-number.is-idle { font-size: 1rem; font-weight: 600; }

        .legend { display: flex; flex-wrap: wrap; gap: 6px 16px; color: var(--muted); font-size: 0.8rem; margin: 0 0 14px; }
        .legend span { display: inline-flex; align-items: center; gap: 6px; }
        .swatch { width: 12px; height: 12px; border-radius: 3px; border: 1.5px solid var(--green); background: var(--green-soft); }
        .swatch.booked { border-color: #c9cfcb; background: var(--gray-soft); }
        .swatch.current { border-color: var(--orange); background: var(--orange-soft); }

        .section-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin: 0 0 10px; }
        .section-title { font-weight: 700; font-size: 1rem; margin: 0; }
        .counts { color: var(--muted); font-size: 0.82rem; white-space: nowrap; }

        .grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 10px;
        }

        .token {
            position: relative;
            aspect-ratio: 1 / 0.86;
            border-radius: 12px;
            display: grid;
            place-items: center;
            font-weight: 600;
            font-size: 1.15rem;
            font-variant-numeric: tabular-nums;
            background: var(--green-soft);
            color: var(--green-ink);
            border: 1px solid var(--green-line);
        }

        /* The padding lifts the number clear of the lock, even on narrow phones. */
        .token.booked { background: var(--gray-soft); color: var(--gray-ink); border-color: #e2e6e3; padding-bottom: 10px; }

        .token.booked::after {
            content: '';
            position: absolute;
            bottom: 5px;
            width: 8px;
            height: 8px;
            background: currentColor;
            -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M17 9V7A5 5 0 0 0 7 7v2a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2zM9 7a3 3 0 0 1 6 0v2H9z'/%3E%3C/svg%3E") center / contain no-repeat;
            mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M17 9V7A5 5 0 0 0 7 7v2a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2zM9 7a3 3 0 0 1 6 0v2H9z'/%3E%3C/svg%3E") center / contain no-repeat;
            opacity: 0.8;
        }

        .token.current {
            background: var(--orange-soft);
            color: var(--orange);
            border: 2px solid var(--orange);
            font-weight: 800;
        }

        .empty { text-align: center; color: var(--muted); padding: 28px 12px; }

        .foot { margin-top: 18px; text-align: center; color: var(--muted); font-size: 0.78rem; line-height: 1.6; }
        .foot .live { display: inline-flex; align-items: center; gap: 6px; }
        .dot { width: 7px; height: 7px; border-radius: 50%; background: var(--green); }
        .foot.is-offline .dot { background: var(--orange); }
        .brand { font-weight: 700; color: var(--green-ink); }

        @media (min-width: 900px) {
            .page { max-width: 760px; padding-top: 32px; }
            .grid { grid-template-columns: repeat(8, minmax(0, 1fr)); }
        }
    </style>
</head>
<body>
<main class="page">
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

    @if(! empty($clinic->timing_labels))
        <section class="card">
            <div class="row">
                <span class="icon icon-plain" aria-hidden="true" style="color: var(--green);">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                </span>
                <div>
                    <p class="title">Clinic timings</p>
                    <ul class="timings">
                        @foreach($clinic->timing_labels as $label)
                            <li>{{ $label }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </section>
    @endif

    @if($doctors->count() > 1)
        <nav class="doctors" aria-label="Choose doctor">
            @foreach($doctors as $tabDoctor)
                <a class="chip {{ $doctor && $doctor->id === $tabDoctor->id ? 'is-active' : '' }}"
                   href="{{ route('public.clinic.doctor', ['clinic' => $clinic->id, 'doctor' => $tabDoctor->id]) }}"
                   @if($doctor && $doctor->id === $tabDoctor->id) aria-current="page" @endif>
                    Dr. {{ trim($tabDoctor->name . ' ' . ($tabDoctor->surname ?? '')) }}
                </a>
            @endforeach
        </nav>
    @endif

    @if(! $board)
        <section class="card empty">No doctors are taking tokens at this clinic yet.</section>
    @else
        <section class="serving" aria-live="polite">
            <span class="serving-label">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="2"/><path d="M8.5 8.5a5 5 0 0 0 0 7M15.5 8.5a5 5 0 0 1 0 7M5.6 5.6a9 9 0 0 0 0 12.8M18.4 5.6a9 9 0 0 1 0 12.8"/></svg>
                Now serving
            </span>
            <span class="serving-number {{ $board['running_token'] === 0 ? 'is-idle' : '' }}" id="servingNumber">
                {{ $board['running_token'] === 0 ? 'Not started' : $pad($board['running_token']) }}
            </span>
        </section>

        <div class="legend" aria-hidden="true">
            <span><i class="swatch"></i> Available</span>
            <span><i class="swatch booked"></i> Booked</span>
            <span><i class="swatch current"></i> Current</span>
        </div>

        <div class="section-head">
            <h2 class="section-title">Today's tokens</h2>
            <span class="counts" id="tokenCounts">{{ $board['booked_count'] }} booked · {{ $board['available_count'] }} available</span>
        </div>

        <div class="grid" id="tokenGrid" role="list">
            @foreach($board['tokens'] as $token)
                <div class="token {{ $token['status'] === 'available' ? '' : $token['status'] }}" role="listitem"
                     aria-label="Token {{ $token['token_no'] }}, {{ $token['status'] === 'current' ? 'now serving' : $token['status'] }}">
                    {{ $pad($token['token_no']) }}
                </div>
            @endforeach
        </div>

        <p class="foot" id="foot">
            <span class="live"><i class="dot"></i> <span id="liveText">Updates automatically · {{ $board['updated_at'] }}</span></span><br>
            Book your token in the <span class="brand">Noraya</span> app
        </p>
    @endif
</main>

@if($board)
<script>
    (function () {
        var url = @json(route('public.clinic.board', ['clinic' => $clinic->id, 'doctor' => $doctor->id]));
        var grid = document.getElementById('tokenGrid');
        var serving = document.getElementById('servingNumber');
        var counts = document.getElementById('tokenCounts');
        var foot = document.getElementById('foot');
        var liveText = document.getElementById('liveText');
        var today = @json($board['date']);
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };

        function render(board) {
            // A new day: reload so the date and timings are right too.
            if (board.date !== today) {
                window.location.reload();
                return;
            }

            serving.textContent = board.running_token === 0 ? 'Not started' : pad(board.running_token);
            serving.classList.toggle('is-idle', board.running_token === 0);
            counts.textContent = board.booked_count + ' booked · ' + board.available_count + ' available';

            var html = '';
            board.tokens.forEach(function (token) {
                var cls = token.status === 'available' ? '' : token.status;
                var label = token.status === 'current' ? 'now serving' : token.status;
                html += '<div class="token ' + cls + '" role="listitem" aria-label="Token ' + token.token_no + ', ' + label + '">' + pad(token.token_no) + '</div>';
            });
            grid.innerHTML = html;

            foot.classList.remove('is-offline');
            liveText.textContent = 'Updates automatically · ' + board.updated_at;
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
