{{--
    Settings > Videos & uploads > Upload18 connection (AVDBCMS 1.3.0). Drawn above the card's fields (the key field is
    below these tools).

    Upload18 (upload18.to) binds each key to a whitelist of public IPs and drops master and shared keys, so every site
    needs its own restricted key (Upload + Read) with this server's IP whitelisted. Members' browsers never get the key:
    for each upload the site asks Upload18 for a short-lived signed storage address. This card:
      - shows, in plain words, what Upload18 says about the saved key (App\Http\Controllers\Admin\Upload18Diagnostics
        Controller::cardConnection()/cardMessage(), never the key itself): a working key, or the one problem to fix - no
        key yet, a key Upload18 refuses, a master key, a missing permission, an IP that is not on the whitelist (with the
        caller IP Upload18 saw and the IPv6 hint), or an answer that is not Upload18's (check the address). The page never
        waits for Upload18 once a key was checked: it shows the last answer and asks again after the page was sent; only a
        key never checked before (or a key, address or IPv4 switch just changed) is asked while the page is made (four
        seconds at most).
      - gives the owner two buttons: "Check connection" (one fresh check now: the key's type and permissions, or the
        problem) and "Show this server's public IP" (one request each to api.ipify.org and api64.ipify.org, only on
        press), so the owner learns which addresses to whitelist.
--}}
@php
    $u18Service = app(\App\Services\Upload18Service::class);
    $u18Card = \App\Http\Controllers\Admin\Upload18DiagnosticsController::cardMessage(
        \App\Http\Controllers\Admin\Upload18DiagnosticsController::cardConnection($u18Service)
    );
    $u18CheckUrl = route('admin.settings.upload18.check');
    $u18DetectUrl = route('admin.settings.upload18.detect-ip');
@endphp
@if ($u18Card['tone'] === 'warn')
    <x-admin.callout type="warn" :title="$u18Card['has_key'] ? __('Check your Upload18 key') : __('Add your Upload18 key')" data-upload18-key-warning>{{ \App\Support\AdminText::html($u18Card['message'] ?? \App\Http\Controllers\Admin\Upload18DiagnosticsController::problemsText($u18Card['problems'])) }}</x-admin.callout>
@elseif ($u18Card['tone'] === 'ok')
    <x-admin.callout type="ok" data-upload18-key-ok>{{ __("Key checked: a restricted key with Upload + Read. Members' browsers never get the key: the site asks Upload18 for a short-lived storage address for each upload.") }}</x-admin.callout>
@endif

<div class="ad-sec-pad" data-upload18-play-host>
    <p class="ad-help">{{ \App\Support\AdminText::html(__('Videos currently play on :host.'), [':host' => '<code dir="ltr">'.e(\App\Support\Upload18\Upload18Playback::host()).'</code>']) }} {{ __('Set the "Upload18 player domain" field below only to pin another one.') }}</p>
</div>

<div class="ad-field" data-upload18-tools>
    <span class="ad-label" id="upload18-tools-label">{{ __('Upload18 connection') }}</span>
    <div class="ad-help">{{ __('Check that Upload18 accepts this key from this server, and find the public IP address to add to the key\'s whitelist. Save first if you just changed the key.') }}</div>
    <div class="ad-control ad-row" role="group" aria-labelledby="upload18-tools-label" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
        <button type="button" class="ad-btn" data-upload18-check>{{ __('Check connection') }}</button>
        <button type="button" class="ad-btn ghost" data-upload18-detect-ip>{{ __('Show this server\'s public IP') }}</button>
    </div>
    <div class="ad-help" style="margin-top:10px" role="status" aria-live="polite" data-upload18-check-result hidden></div>
    <div class="ad-help" style="margin-top:8px" role="status" aria-live="polite" data-upload18-ip-result hidden></div>
    <div class="ad-help" style="margin-top:8px">{{ __('"Show this server\'s public IP" asks ipify.org (api.ipify.org and api64.ipify.org) for this server\'s public addresses. It sends nothing else.') }}</div>
</div>
<script>
(function () {
    var box = document.querySelector('[data-upload18-tools]');
    if (!box || !window.fetch) return;

    var token = @json(csrf_token());
    var checkUrl = @json($u18CheckUrl);
    var detectUrl = @json($u18DetectUrl);
    var busyText = @json(__('Checking...'));
    var askingText = @json(__('Asking ipify.org...'));
    var failText = @json(__('Could not reach your site. Try again.'));

    function post(url) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token }
        }).then(function (res) { return res.json().catch(function () { return {}; }); });
    }

    // The answer's main line, then its second line when there is one (the key's permissions, change protection).
    function show(el, ok, text, details) {
        el.hidden = false;
        el.textContent = text || '';
        if (details) {
            el.appendChild(document.createElement('br'));
            el.appendChild(document.createTextNode(details));
        }
        el.classList.toggle('is-ok', ok === true);
        el.classList.toggle('is-warn', ok === false);
    }

    var checkBtn = box.querySelector('[data-upload18-check]');
    var checkOut = box.querySelector('[data-upload18-check-result]');
    if (checkBtn && checkOut) {
        checkBtn.addEventListener('click', function () {
            checkBtn.disabled = true;
            show(checkOut, null, busyText);
            post(checkUrl).then(function (data) {
                show(checkOut, data.ok === true, data.message || failText, data.details || '');
            }).catch(function () {
                show(checkOut, false, failText);
            }).then(function () { checkBtn.disabled = false; });
        });
    }

    var detectBtn = box.querySelector('[data-upload18-detect-ip]');
    var ipOut = box.querySelector('[data-upload18-ip-result]');
    if (detectBtn && ipOut) {
        detectBtn.addEventListener('click', function () {
            detectBtn.disabled = true;
            show(ipOut, null, askingText);
            post(detectUrl).then(function (data) {
                ipOut.hidden = false;
                ipOut.classList.toggle('is-ok', data.ok === true);
                ipOut.classList.toggle('is-warn', data.ok !== true);
                ipOut.textContent = '';
                if (data.addresses && data.addresses.length) {
                    data.addresses.forEach(function (ip, i) {
                        if (i) ipOut.appendChild(document.createTextNode('  '));
                        var code = document.createElement('code');
                        code.setAttribute('dir', 'ltr');
                        code.textContent = ip;
                        ipOut.appendChild(code);
                    });
                    if (data.message) {
                        ipOut.appendChild(document.createElement('br'));
                        ipOut.appendChild(document.createTextNode(data.message));
                    }
                } else {
                    ipOut.textContent = data.message || failText;
                }
            }).catch(function () {
                show(ipOut, false, failText);
            }).then(function () { detectBtn.disabled = false; });
        });
    }
})();
</script>
