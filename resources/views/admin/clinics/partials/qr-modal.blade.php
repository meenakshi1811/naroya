{{-- QR code and links for the clinic's public token page (no login needed to open them). --}}
@php
    $publicUrl = route('public.clinic', $clinic->id);
    $publicDoctors = $members
        ->where('role', \App\Models\User::ROLE_DOCTOR)
        ->where('chrApproval', 'Y')
        ->sortBy('name');
    $qrFileName = \Illuminate\Support\Str::slug($clinic->name) . '-token-qr.png';
@endphp

<div class="modal fade cm-modal" id="clinicQrModal" tabindex="-1" aria-labelledby="clinicQrTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="clinicQrTitle">Token page &amp; QR code</h5>
                    <p class="cm-muted cm-small mb-0">Patients scan it to see today's tokens and who is being served. No login needed; patient names are never shown.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="cm-qr-box">
                    <div id="clinicQrCanvas" class="cm-qr-canvas" aria-label="QR code for {{ $clinic->name }}'s token page"></div>
                    <div class="fw-semibold mt-2" style="color: var(--cm-ink);">{{ $clinic->name }}</div>
                    <div class="cm-small cm-muted">Scan to see today's tokens</div>
                </div>

                <label class="form-label mt-3 mb-1" for="clinicQrUrl">Clinic link</label>
                <div class="input-group">
                    <input type="text" class="form-control" id="clinicQrUrl" value="{{ $publicUrl }}" readonly>
                    <button type="button" class="btn btn-light" data-copy-target="clinicQrUrl"><i class="bi bi-clipboard"></i> Copy</button>
                </div>

                <p class="cm-small cm-muted mt-2 mb-0">
                    Each patient's own link adds the doctor and their token:
                    <code>{{ preg_replace('#^https?://#i', '', $publicUrl) }}/doctor/{doctor id}/token/{token no}</code>.
                    The doctor app's patient list gives it ready to share.
                </p>

                @if($publicDoctors->count() > 1)
                    <div class="form-label mt-3 mb-1">Direct link for each doctor</div>
                    <ul class="cm-qr-doctors">
                        @foreach($publicDoctors as $publicDoctor)
                            @php $doctorUrl = route('public.clinic.doctor', ['clinic' => $clinic->id, 'doctor' => $publicDoctor->id]); @endphp
                            <li>
                                <span>Dr. {{ trim($publicDoctor->name . ' ' . ($publicDoctor->surname ?? '')) }}</span>
                                <a href="{{ $doctorUrl }}" target="_blank" rel="noopener">{{ preg_replace('#^https?://#i', '', $doctorUrl) }}</a>
                            </li>
                        @endforeach
                    </ul>
                @elseif($publicDoctors->isEmpty())
                    <p class="cm-small cm-muted mt-3 mb-0">No approved doctors are linked yet, so the page has no tokens to show.</p>
                @endif
            </div>
            <div class="modal-footer">
                <a href="{{ $publicUrl }}" target="_blank" rel="noopener" class="btn btn-light"><i class="bi bi-box-arrow-up-right me-1"></i> Open page</a>
                <button type="button" class="btn btn-primary" id="clinicQrDownload"><i class="bi bi-download me-1"></i> Download QR</button>
            </div>
        </div>
    </div>
</div>

<style>
    .cm-qr-box { text-align: center; padding: 6px 0 2px; }
    .cm-qr-canvas { display: inline-block; padding: 12px; background: #fff; border: 1px solid var(--cm-border); border-radius: 14px; }
    .cm-qr-canvas img, .cm-qr-canvas canvas { display: block; width: 200px; height: 200px; }
    .cm-qr-doctors { list-style: none; padding: 0; margin: 0; border: 1px solid var(--cm-border); border-radius: 10px; }
    .cm-qr-doctors li { display: flex; justify-content: space-between; gap: 12px; padding: 8px 12px; font-size: 0.88rem; }
    .cm-qr-doctors li + li { border-top: 1px solid var(--cm-border); }
    .cm-qr-doctors a { color: var(--cm-primary-ink); text-decoration: none; overflow-wrap: anywhere; text-align: right; }
</style>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
    (function () {
        var url = @json($publicUrl);
        var fileName = @json($qrFileName);
        var holder = document.getElementById('clinicQrCanvas');
        var drawn = false;

        function draw() {
            if (drawn || typeof QRCode === 'undefined') {
                return;
            }

            // Drawn large and shown at 200px, so the downloaded PNG prints sharply.
            new QRCode(holder, { text: url, width: 600, height: 600, colorDark: '#111827', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
            drawn = true;
        }

        document.getElementById('clinicQrModal').addEventListener('shown.bs.modal', draw);

        document.getElementById('clinicQrDownload').addEventListener('click', function () {
            draw();
            var canvas = holder.querySelector('canvas');
            if (!canvas) {
                return;
            }

            // White border around the code so it scans well when printed.
            var margin = 48;
            var out = document.createElement('canvas');
            out.width = canvas.width + margin * 2;
            out.height = canvas.height + margin * 2;
            var ctx = out.getContext('2d');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, out.width, out.height);
            ctx.drawImage(canvas, margin, margin);

            var link = document.createElement('a');
            link.href = out.toDataURL('image/png');
            link.download = fileName;
            link.click();
        });

        document.querySelectorAll('[data-copy-target]').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById(button.getAttribute('data-copy-target'));
                var done = function () {
                    button.innerHTML = '<i class="bi bi-check2"></i> Copied';
                    setTimeout(function () { button.innerHTML = '<i class="bi bi-clipboard"></i> Copy'; }, 1500);
                };

                if (navigator.clipboard) {
                    navigator.clipboard.writeText(input.value).then(done);
                } else {
                    input.select();
                    document.execCommand('copy');
                    done();
                }
            });
        });
    })();
</script>
