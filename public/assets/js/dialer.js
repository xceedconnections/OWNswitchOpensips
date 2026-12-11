/* Online Web Dialer — JsSIP softphone with VU meter, mute, volume, timer. */
(function () {
    'use strict';

    var root = document.getElementById('os-dialer');
    if (!root || typeof JsSIP === 'undefined') {
        return;
    }

    var statusEl = document.getElementById('os-dialer-status');
    var linkEl = document.getElementById('os-dialer-link');
    var linkText = document.getElementById('os-dialer-link-text');
    var timerEl = document.getElementById('os-dialer-timer');
    var accountEl = document.getElementById('os-dialer-account');
    var cliEl = document.getElementById('os-dialer-cli');
    var cliForcedBadge = document.getElementById('os-dialer-cli-forced');
    var numberEl = document.getElementById('os-dialer-number');
    var callBtn = document.getElementById('os-dialer-call');
    var hangBtn = document.getElementById('os-dialer-hangup');
    var backBtn = document.getElementById('os-dialer-back');
    var muteBtn = document.getElementById('os-dialer-mute');
    var muteIcon = document.getElementById('os-dialer-mute-icon');
    var volumeEl = document.getElementById('os-dialer-volume');
    var remoteAudio = document.getElementById('os-dialer-remote');
    var vuEl = document.getElementById('os-dialer-vu');
    var csrfEl = root.querySelector('input[name="_csrf"]');
    var credUrl = root.getAttribute('data-cred') || '';
    var historyUrl = root.getAttribute('data-history') || '';
    var historyBtn = document.getElementById('os-dialer-history');
    var historyPanel = document.getElementById('os-dialer-history-panel');
    var historyList = document.getElementById('os-dialer-history-list');
    var historyClose = document.getElementById('os-dialer-history-close');
    var suggestEl = document.getElementById('os-dialer-suggest');

    var ua = null;
    var session = null;
    var registered = false;
    var clientIp = '';
    var sipDomain = root.getAttribute('data-domain') || '';
    var muted = false;
    var localStream = null;
    var audioCtx = null;
    var analyser = null;
    var vuRaf = 0;
    var callStartedAt = 0;
    var timerIv = 0;
    /** @type {string[]} recent CDR dial digits (newest first, unique) */
    var dialMemory = [];
    var suggestNumber = '';
    var suggestRows = [];
    var suggestTimer = 0;
    var suggestReq = 0;
    var historyCache = null;
    var historyOpen = false;
    var historyRefreshTimer = 0;
    var forcedCli = '';
    var ringCtx = null;
    var ringOsc = null;
    var ringGain = null;
    var ringTimer = 0;

    function setStatus(text) {
        if (statusEl) {
            statusEl.textContent = text;
        }
    }

    function stopRingback() {
        if (ringTimer) {
            window.clearInterval(ringTimer);
            ringTimer = 0;
        }
        try {
            if (ringOsc) { ringOsc.stop(); }
        } catch (e) { /* ignore */ }
        ringOsc = null;
        ringGain = null;
        if (ringCtx) {
            try { ringCtx.close(); } catch (e2) { /* ignore */ }
            ringCtx = null;
        }
    }

    function startRingback() {
        stopRingback();
        try {
            var AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) { return; }
            ringCtx = new AC();
            ringGain = ringCtx.createGain();
            ringGain.gain.value = 0;
            ringGain.connect(ringCtx.destination);
            ringOsc = ringCtx.createOscillator();
            ringOsc.type = 'sine';
            ringOsc.frequency.value = 440;
            ringOsc.connect(ringGain);
            ringOsc.start();
            var on = true;
            ringGain.gain.value = 0.08;
            ringTimer = window.setInterval(function () {
                if (!ringGain) { return; }
                on = !on;
                ringGain.gain.value = on ? 0.08 : 0;
            }, 2000);
        } catch (e) { /* ignore */ }
    }

    /** Patch remote SDP so Chrome accepts rtpengine answers that omit BUNDLE/rtcp-mux. */
    function fixRemoteSdp(sdp) {
        var out = String(sdp || '');
        if (!out) { return out; }
        if (out.indexOf('m=audio') === -1) { return out; }
        if (/m=audio \d+ RTP\/SAVPF/i.test(out) && !/UDP\/TLS\/RTP\/SAVPF/i.test(out)) {
            out = out.replace(/m=audio (\d+) RTP\/SAVPF/i, 'm=audio $1 UDP/TLS/RTP/SAVPF');
        }
        if (out.indexOf('a=group:BUNDLE') === -1) {
            out = out.replace(/(o=[^\r\n]+)/, '$1\r\na=group:BUNDLE 0');
        }
        if (out.indexOf('a=mid:') === -1) {
            out = out.replace(/(m=audio[^\r\n]*)/, '$1\r\na=mid:0');
        }
        if (out.indexOf('a=rtcp-mux') === -1) {
            out = out.replace(/(m=audio[^\r\n]*)/, '$1\r\na=rtcp-mux');
        }
        return out;
    }

    function setLink(state, label) {
        if (linkEl) {
            linkEl.setAttribute('data-state', state);
        }
        if (linkText) {
            linkText.textContent = label;
        }
    }

    function usableIp(value) {
        var ip = String(value || '').trim();
        if (!ip || /[\s\r\n]/.test(ip)) {
            return '';
        }
        if (ip === '::1' || ip.indexOf('127.') === 0) {
            return '';
        }
        if (/^(\d{1,3}\.){3}\d{1,3}$/.test(ip) || /^[0-9a-fA-F:]+$/.test(ip)) {
            return ip;
        }
        return '';
    }

    function dialDigits(value) {
        return String(value || '').replace(/[^\d*#]/g, '');
    }

    function cliDigits(value) {
        return String(value || '').replace(/\D+/g, '');
    }

    function formatTimer(sec) {
        var m = Math.floor(sec / 60);
        var s = sec % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function startTimer() {
        stopTimer();
        callStartedAt = Date.now();
        if (timerEl) {
            timerEl.hidden = false;
            timerEl.textContent = '00:00';
        }
        timerIv = window.setInterval(function () {
            if (!timerEl) { return; }
            timerEl.textContent = formatTimer(Math.floor((Date.now() - callStartedAt) / 1000));
        }, 250);
    }

    function stopTimer() {
        if (timerIv) {
            window.clearInterval(timerIv);
            timerIv = 0;
        }
        callStartedAt = 0;
        if (timerEl) {
            timerEl.hidden = true;
            timerEl.textContent = '00:00';
        }
    }

    function paintVu(level) {
        if (!vuEl) { return; }
        var bars = vuEl.querySelectorAll('span');
        var n = bars.length;
        var lit = Math.round(level * n);
        for (var i = 0; i < n; i++) {
            bars[i].classList.toggle('is-on', i < lit);
            bars[i].classList.toggle('is-hot', i < lit && i >= n - 2);
        }
    }

    function stopVu() {
        if (vuRaf) {
            window.cancelAnimationFrame(vuRaf);
            vuRaf = 0;
        }
        paintVu(0);
        if (localStream) {
            localStream.getTracks().forEach(function (t) { t.stop(); });
            localStream = null;
        }
        analyser = null;
        if (audioCtx) {
            try { audioCtx.close(); } catch (e) { /* ignore */ }
            audioCtx = null;
        }
    }

    function tickVu() {
        if (!analyser) { return; }
        var data = new Uint8Array(analyser.frequencyBinCount);
        analyser.getByteTimeDomainData(data);
        var sum = 0;
        for (var i = 0; i < data.length; i++) {
            var v = (data[i] - 128) / 128;
            sum += v * v;
        }
        var rms = Math.sqrt(sum / data.length);
        var level = muted ? 0 : Math.min(1, rms * 4.5);
        paintVu(level);
        vuRaf = window.requestAnimationFrame(tickVu);
    }

    function startVu(stream) {
        stopVu();
        localStream = stream;
        try {
            audioCtx = new (window.AudioContext || window.webkitAudioContext)();
            var src = audioCtx.createMediaStreamSource(stream);
            analyser = audioCtx.createAnalyser();
            analyser.fftSize = 256;
            src.connect(analyser);
            tickVu();
        } catch (e) {
            paintVu(0);
        }
    }

    function applyMute() {
        var tracks = [];
        if (localStream) {
            tracks = tracks.concat(localStream.getAudioTracks());
        }
        if (session && session.connection) {
            session.connection.getSenders().forEach(function (sender) {
                if (sender.track && sender.track.kind === 'audio') {
                    tracks.push(sender.track);
                }
            });
        }
        tracks.forEach(function (t) { t.enabled = !muted; });
        if (muteBtn) {
            muteBtn.setAttribute('aria-pressed', muted ? 'true' : 'false');
            muteBtn.classList.toggle('is-muted', muted);
            muteBtn.title = muted ? 'Unmute microphone' : 'Mute microphone';
        }
        if (muteIcon) {
            muteIcon.className = muted ? 'bi bi-mic-mute-fill' : 'bi bi-mic-fill';
        }
        if (muted) {
            paintVu(0);
        }
    }

    function applyVolume() {
        if (remoteAudio && volumeEl) {
            remoteAudio.volume = Math.max(0, Math.min(1, Number(volumeEl.value) / 100));
        }
    }

    function attachRemote(pc) {
        if (!pc || !remoteAudio) { return; }
        var bind = function () {
            var streams = pc.getRemoteStreams ? pc.getRemoteStreams() : [];
            if (streams && streams[0]) {
                remoteAudio.srcObject = streams[0];
                applyVolume();
                remoteAudio.play().catch(function () { /* autoplay until gesture */ });
                return;
            }
            var receivers = pc.getReceivers ? pc.getReceivers() : [];
            var tracks = [];
            receivers.forEach(function (r) {
                if (r.track && r.track.kind === 'audio') {
                    tracks.push(r.track);
                }
            });
            if (tracks.length) {
                remoteAudio.srcObject = new MediaStream(tracks);
                applyVolume();
                remoteAudio.play().catch(function () { /* ignore */ });
            }
        };
        pc.addEventListener('track', bind);
        pc.addEventListener('addstream', bind);
        bind();
    }

    function callActive() {
        return !!(session && !session.isEnded());
    }

    function endCall() {
        if (session) {
            try { session.terminate(); } catch (e) { /* ignore */ }
        }
    }

    function stopUa() {
        registered = false;
        endCall();
        session = null;
        stopTimer();
        stopVu();
        if (remoteAudio) {
            remoteAudio.srcObject = null;
        }
        if (ua) {
            try { ua.stop(); } catch (e) { /* ignore */ }
            ua = null;
        }
        muted = false;
        applyMute();
        if (hangBtn) { hangBtn.disabled = true; }
        if (callBtn) { callBtn.disabled = false; }
        setLink('offline', 'Disconnected');
        // Keep forced CLI visible while switching accounts; cleared in applyForcedCli on next load
    }

    function applyForcedCli(cred) {
        forcedCli = '';
        var mode = String(cred && cred.caller_id_mode ? cred.caller_id_mode : '').toLowerCase();
        var cid = cliDigits(cred && cred.caller_id ? cred.caller_id : '');
        var isForced = !!(cred && cred.cli_forced) || (mode === 'fixed' && cid.length >= 3);
        if (isForced && cid.length >= 3) {
            forcedCli = cid;
            if (cliEl) {
                cliEl.value = cid;
                cliEl.readOnly = true;
                cliEl.classList.add('is-forced');
                cliEl.placeholder = 'Portal forced CallerID';
                cliEl.title = 'CallerID mode is Portal forced — this number is set on the SIP user';
            }
            if (cliForcedBadge) {
                cliForcedBadge.hidden = false;
            }
            return;
        }
        if (cliEl) {
            cliEl.value = '';
            cliEl.readOnly = false;
            cliEl.classList.remove('is-forced');
            cliEl.placeholder = 'Optional — blank uses the SIP user default';
            cliEl.title = '';
        }
        if (cliForcedBadge) {
            cliForcedBadge.hidden = true;
        }
    }

    function startUa(cred) {
        stopUa();
        sipDomain = cred.domain || sipDomain || '';
        applyForcedCli(cred || {});
        if (!cred.webrtc_enabled) {
            setStatus('WebRTC is not ready. Ask an administrator to Enable WebRTC under Settings.');
            setLink('offline', 'Disconnected');
            return;
        }
        if (!sipDomain) {
            setStatus('No SSL domain is set. Install a certificate under Settings → SSL.');
            setLink('offline', 'Disconnected');
            return;
        }
        setLink('connecting', 'Connecting');
        clientIp = usableIp(cred.client_ip);
        // nginx terminates WSS → plain WS to OpenSIPS proto_ws. Via must say WS
        // (not WSS) or Sofia drops replies: "invalid transport SIP/2.0/WSS".
        var socket = new JsSIP.WebSocketInterface(cred.ws_url);
        socket.via_transport = 'WS';
        var displayName = forcedCli !== '' ? forcedCli : cred.username;
        ua = new JsSIP.UA({
            sockets: [socket],
            uri: 'sip:' + cred.username + '@' + sipDomain,
            password: cred.password,
            authorization_user: cred.username,
            display_name: displayName,
            register: true,
            register_expires: 300,
            session_timers: false,
            connection_recovery_min_interval: 2,
            connection_recovery_max_interval: 30
        });
        ua.on('connecting', function () {
            setStatus('Connecting to ' + sipDomain + '…');
            setLink('connecting', 'Connecting');
        });
        ua.on('connected', function () {
            setStatus('Registering ' + cred.username + '…');
            setLink('connecting', 'Connecting');
        });
        ua.on('registered', function () {
            registered = true;
            setStatus('Connected as ' + cred.username);
            setLink('online', 'Connected');
            navigator.mediaDevices.getUserMedia({ audio: true, video: false })
                .then(function (stream) { startVu(stream); })
                .catch(function () { paintVu(0); });
        });
        ua.on('unregistered', function () {
            registered = false;
            setStatus('Disconnected');
            setLink('offline', 'Disconnected');
            stopVu();
        });
        ua.on('registrationFailed', function (ev) {
            registered = false;
            var cause = ev && ev.cause ? ev.cause : 'failed';
            var code = ev && ev.response && ev.response.status_code ? (' (' + ev.response.status_code + ')') : '';
            setStatus('Registration failed: ' + cause + code);
            setLink('offline', 'Disconnected');
            stopVu();
        });
        ua.on('disconnected', function (ev) {
            if (!registered) {
                var cause = ev && ev.cause ? String(ev.cause) : '';
                setStatus(cause && cause !== 'error' ? ('Disconnected: ' + cause) : 'WebSocket disconnected');
                setLink('offline', 'Disconnected');
            }
        });
        ua.start();
    }

    function loadAccount() {
        if (!accountEl || !csrfEl) { return; }
        setStatus('Loading SIP user…');
        setLink('connecting', 'Connecting');
        var body = new FormData();
        body.append('_csrf', csrfEl.value);
        body.append('sip_account_id', accountEl.value);
        fetch(credUrl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data || !data.ok) {
                    stopUa();
                    setStatus((data && data.error) || 'Cannot use this SIP user');
                    return;
                }
                startUa(data);
                loadDialMemory(true);
            })
            .catch(function () {
                stopUa();
                setStatus('Could not load the SIP user');
            });
    }

    function rememberDial(num) {
        var digits = dialDigits(num);
        if (!digits) { return; }
        dialMemory = [digits].concat(dialMemory.filter(function (n) { return n !== digits; })).slice(0, 100);
    }

    function hideSuggest() {
        suggestNumber = '';
        suggestRows = [];
        if (suggestTimer) {
            window.clearTimeout(suggestTimer);
            suggestTimer = 0;
        }
        if (suggestEl) {
            suggestEl.hidden = true;
            suggestEl.innerHTML = '';
        }
    }

    function pickSuggest(num) {
        if (!numberEl || !num) { return false; }
        numberEl.value = dialDigits(num).slice(0, 32);
        rememberDial(numberEl.value);
        hideSuggest();
        numberEl.focus();
        return true;
    }

    function acceptSuggest() {
        return pickSuggest(suggestNumber);
    }

    function renderSuggest(typed, rows) {
        if (!suggestEl) { return; }
        suggestEl.innerHTML = '';
        suggestRows = rows || [];
        if (!suggestRows.length) {
            hideSuggest();
            return;
        }
        suggestNumber = dialDigits(suggestRows[0].number || '');
        suggestRows.forEach(function (row, idx) {
            var n = dialDigits(row.number || '');
            if (!n) { return; }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'os-phone-suggest-item';
            btn.setAttribute('role', 'option');
            var prefix = n.slice(0, typed.length);
            var rest = n.slice(typed.length);
            var meta = row.connected
                ? ('Answered ' + formatDur(row.duration))
                : (row.disposition || 'No answer');
            if (row.at) { meta += ' · ' + row.at; }
            btn.innerHTML =
                '<span class="os-phone-suggest-match"></span><span class="os-phone-suggest-rest"></span>' +
                '<span class="os-phone-suggest-meta"></span>';
            btn.querySelector('.os-phone-suggest-match').textContent = prefix;
            btn.querySelector('.os-phone-suggest-rest').textContent = rest;
            btn.querySelector('.os-phone-suggest-meta').textContent = meta;
            btn.addEventListener('click', function () {
                pickSuggest(n);
            });
            if (idx === 0) {
                btn.setAttribute('aria-selected', 'true');
            }
            suggestEl.appendChild(btn);
        });
        suggestEl.hidden = false;
    }

    function refreshSuggest() {
        if (!numberEl || callActive()) {
            hideSuggest();
            return;
        }
        var typed = dialDigits(numberEl.value);
        if (typed.length < 2 || !accountEl || !csrfEl || !historyUrl) {
            hideSuggest();
            return;
        }
        if (suggestTimer) {
            window.clearTimeout(suggestTimer);
        }
        suggestTimer = window.setTimeout(function () {
            suggestTimer = 0;
            var req = ++suggestReq;
            var body = new FormData();
            body.append('_csrf', csrfEl.value);
            body.append('sip_account_id', accountEl.value);
            body.append('q', typed);
            body.append('limit', '20');
            fetch(historyUrl, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (req !== suggestReq) { return; }
                    if (dialDigits(numberEl.value) !== typed || callActive()) { return; }
                    var rows = (data && data.ok && data.rows) ? data.rows : [];
                    // Prefer numbers longer than the typed prefix (completion), else still show matches
                    var longer = rows.filter(function (r) {
                        return dialDigits(r.number || '').length > typed.length;
                    });
                    renderSuggest(typed, longer.length ? longer : rows);
                })
                .catch(function () { /* keep quiet */ });
        }, 180);
    }

    function loadDialMemory(force) {
        if (!accountEl || !csrfEl || !historyUrl) { return; }
        if (!force && historyCache && historyCache.id === accountEl.value) {
            dialMemory = historyCache.nums.slice();
            return;
        }
        fetchHistoryRows(20, null).then(function (rows) {
            var nums = [];
            var seen = {};
            rows.forEach(function (row) {
                var n = dialDigits(row.number || '');
                if (!n || seen[n]) { return; }
                seen[n] = true;
                nums.push(n);
            });
            dialMemory = nums;
            historyCache = { id: accountEl.value, nums: nums.slice() };
        });
    }

    function fetchHistoryRows(limit, q) {
        if (!accountEl || !csrfEl || !historyUrl) {
            return Promise.resolve([]);
        }
        var body = new FormData();
        body.append('_csrf', csrfEl.value);
        body.append('sip_account_id', accountEl.value);
        body.append('limit', String(limit || 20));
        if (q) {
            body.append('q', q);
        }
        return fetch(historyUrl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data || !data.ok) { return []; }
                return data.rows || [];
            })
            .catch(function () { return []; });
    }

    function scheduleHistoryReload() {
        if (historyRefreshTimer) {
            window.clearTimeout(historyRefreshTimer);
        }
        // CDRs may land a moment after hangup
        historyRefreshTimer = window.setTimeout(function () {
            historyRefreshTimer = 0;
            historyCache = null;
            loadDialMemory(true);
            if (historyOpen || (historyPanel && !historyPanel.hidden)) {
                openHistory(true);
            }
        }, 1200);
    }

    function appendKey(key) {
        if (callActive()) {
            try { session.sendDTMF(key); } catch (e) { /* ignore */ }
            return;
        }
        if (!numberEl) { return; }
        if (numberEl.value.length >= 32) { return; }
        numberEl.value += key;
        refreshSuggest();
    }

    function placeCall() {
        if (!ua || !registered || !numberEl) {
            setStatus('Connect a SIP user before calling');
            return;
        }
        if (callActive()) {
            return;
        }
        var dest = dialDigits(numberEl.value);
        if (dest === '') {
            setStatus('Enter a number');
            return;
        }
        numberEl.value = dest;
        rememberDial(dest);
        hideSuggest();
        var headers = [];
        // Portal Forced CallerID always wins for this SIP user; otherwise optional field.
        var cli = forcedCli !== '' ? forcedCli : cliDigits(cliEl ? cliEl.value : '');
        if (forcedCli !== '' && cliEl) {
            cliEl.value = forcedCli;
        }
        if (cli !== '') {
            // OpenSIPS apply_sip_cid reads X-Ownswitch-Cli first (webphone CallerID field)
            headers.push('X-Ownswitch-Cli: ' + cli);
            headers.push('P-Preferred-Identity: <sip:' + cli + '@' + sipDomain + '>');
            headers.push('Remote-Party-ID: <sip:' + cli + '@' + sipDomain + '>;party=calling;privacy=off;screen=yes');
        }
        if (clientIp !== '') {
            headers.push('X-Ownswitch-Client-IP: ' + clientIp);
        }
        setStatus('Calling ' + dest + '…');
        setLink('calling', 'Calling');
        // STUN for ICE; media is bridged by rtpengine on the switch (WebRTC↔RTP).
        session = ua.call('sip:' + dest + '@' + sipDomain, {
            extraHeaders: headers,
            mediaConstraints: { audio: true, video: false },
            pcConfig: {
                iceServers: [{ urls: 'stun:stun.l.google.com:19302' }],
                iceTransportPolicy: 'all'
            },
            rtcOfferConstraints: { offerToReceiveAudio: true, offerToReceiveVideo: false }
        });
        if (callBtn) { callBtn.disabled = true; }
        if (hangBtn) { hangBtn.disabled = false; }
        if (session.connection) {
            attachRemote(session.connection);
        }
        session.on('peerconnection', function (ev) {
            attachRemote(ev.peerconnection || session.connection);
        });
        // Fix incomplete rtpengine answers before Chrome setRemoteDescription.
        session.on('sdp', function (data) {
            if (!data || data.originator !== 'remote' || !data.sdp) { return; }
            data.sdp = fixRemoteSdp(data.sdp);
        });
        session.on('progress', function () {
            setStatus('Ringing ' + dest + '…');
            setLink('calling', 'Ringing');
            startRingback();
        });
        session.on('accepted', function () {
            stopRingback();
            setStatus('In call with ' + dest);
            setLink('online', 'Connected');
            startTimer();
            applyMute();
            applyVolume();
            scheduleHistoryReload();
        });
        session.on('confirmed', function () {
            stopRingback();
            setStatus('In call with ' + dest);
            setLink('online', 'Connected');
            if (!callStartedAt) {
                startTimer();
            }
            applyMute();
            applyVolume();
        });
        session.on('ended', function () {
            stopRingback();
            session = null;
            stopTimer();
            if (callBtn) { callBtn.disabled = false; }
            if (hangBtn) { hangBtn.disabled = true; }
            setStatus(registered ? 'Connected as ' + (accountEl.options[accountEl.selectedIndex].text || '') : 'Call ended');
            setLink(registered ? 'online' : 'offline', registered ? 'Connected' : 'Disconnected');
            scheduleHistoryReload();
        });
        session.on('failed', function (ev) {
            stopRingback();
            session = null;
            stopTimer();
            if (callBtn) { callBtn.disabled = false; }
            if (hangBtn) { hangBtn.disabled = true; }
            var cause = ev && ev.cause ? ev.cause : 'failed';
            setStatus('Call failed: ' + cause);
            setLink(registered ? 'online' : 'offline', registered ? 'Connected' : 'Disconnected');
            scheduleHistoryReload();
        });
    }

    root.querySelectorAll('.os-phone-key').forEach(function (btn) {
        btn.addEventListener('click', function () {
            appendKey(btn.getAttribute('data-key') || '');
        });
    });
    if (backBtn && numberEl) {
        backBtn.addEventListener('click', function () {
            if (callActive()) { return; }
            numberEl.value = numberEl.value.slice(0, -1);
            numberEl.focus();
            refreshSuggest();
        });
    }
    if (callBtn) { callBtn.addEventListener('click', placeCall); }
    if (hangBtn) { hangBtn.addEventListener('click', endCall); }
    if (muteBtn) {
        muteBtn.addEventListener('click', function () {
            muted = !muted;
            applyMute();
        });
    }
    if (volumeEl) {
        volumeEl.addEventListener('input', applyVolume);
        applyVolume();
    }
    if (accountEl) { accountEl.addEventListener('change', loadAccount); }

    function closeHistory() {
        historyOpen = false;
        if (historyPanel) { historyPanel.hidden = true; }
        if (historyBtn) { historyBtn.setAttribute('aria-expanded', 'false'); }
    }

    function formatDur(sec) {
        sec = Math.max(0, parseInt(sec, 10) || 0);
        var m = Math.floor(sec / 60);
        var s = sec % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function renderHistory(rows) {
        if (!historyList) { return; }
        historyList.innerHTML = '';
        if (!rows || !rows.length) {
            historyList.innerHTML = '<div class="os-phone-history-empty">No recent dials</div>';
            return;
        }
        rows.slice(0, 20).forEach(function (row) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'os-phone-history-item ' + (row.connected ? 'is-ok' : 'is-miss');
            var flag = row.connected ? ('Answered ' + formatDur(row.duration)) : (row.disposition || 'No answer');
            btn.innerHTML =
                '<span class="os-phone-history-num"></span>' +
                '<span class="os-phone-history-flag"></span>' +
                '<span class="os-phone-history-meta"><span class="os-phone-history-at"></span><span></span></span>';
            btn.querySelector('.os-phone-history-num').textContent = row.number || '';
            btn.querySelector('.os-phone-history-flag').textContent = flag;
            btn.querySelector('.os-phone-history-at').textContent = row.at || '';
            btn.addEventListener('click', function () {
                if (numberEl) {
                    numberEl.value = dialDigits(row.number || '').slice(0, 32);
                    numberEl.focus();
                    rememberDial(numberEl.value);
                    hideSuggest();
                }
                closeHistory();
            });
            historyList.appendChild(btn);
        });
    }

    function openHistory(silent) {
        if (!historyPanel || !accountEl || !csrfEl || !historyUrl) { return; }
        historyOpen = true;
        historyPanel.hidden = false;
        if (historyBtn) { historyBtn.setAttribute('aria-expanded', 'true'); }
        if (historyList && !silent) {
            historyList.innerHTML = '<div class="os-phone-history-empty">Loading…</div>';
        }
        fetchHistoryRows(20, null).then(function (rows) {
            var nums = [];
            var seen = {};
            rows.forEach(function (row) {
                var n = dialDigits(row.number || '');
                if (!n || seen[n]) { return; }
                seen[n] = true;
                nums.push(n);
            });
            dialMemory = nums;
            historyCache = { id: accountEl.value, nums: nums.slice() };
            if (!historyOpen && historyPanel && historyPanel.hidden) { return; }
            renderHistory(rows);
        });
    }

    if (historyBtn) {
        historyBtn.addEventListener('click', function () {
            if (historyPanel && !historyPanel.hidden) {
                closeHistory();
                return;
            }
            openHistory(false);
        });
    }
    if (historyClose) {
        historyClose.addEventListener('click', closeHistory);
    }
    if (accountEl) {
        accountEl.addEventListener('change', function () {
            closeHistory();
            hideSuggest();
            dialMemory = [];
            historyCache = null;
        });
    }

    if (numberEl) {
        numberEl.addEventListener('paste', function (ev) {
            ev.preventDefault();
            var text = '';
            if (ev.clipboardData) {
                text = ev.clipboardData.getData('text') || '';
            }
            var cleaned = dialDigits(text);
            if (!cleaned) { return; }
            var start = numberEl.selectionStart || 0;
            var end = numberEl.selectionEnd || 0;
            var next = (numberEl.value.slice(0, start) + cleaned + numberEl.value.slice(end)).slice(0, 32);
            numberEl.value = dialDigits(next);
            refreshSuggest();
        });
        numberEl.addEventListener('input', function () {
            var pos = numberEl.selectionStart || numberEl.value.length;
            var before = numberEl.value.slice(0, pos);
            var cleaned = dialDigits(numberEl.value);
            numberEl.value = cleaned.slice(0, 32);
            var newPos = dialDigits(before).length;
            numberEl.setSelectionRange(newPos, newPos);
            refreshSuggest();
        });
    }

    document.addEventListener('keydown', function (ev) {
        var tag = (ev.target && ev.target.tagName) || '';
        if (ev.key === 'Escape') {
            if (callActive()) {
                ev.preventDefault();
                endCall();
                return;
            }
            if (suggestNumber) {
                ev.preventDefault();
                hideSuggest();
            }
            return;
        }
        if ((ev.key === 'Tab' || ev.key === 'ArrowRight') && suggestNumber && !callActive()) {
            if (tag === 'INPUT' || tag === 'SELECT' || !tag) {
                ev.preventDefault();
                acceptSuggest();
                return;
            }
        }
        if (ev.key === 'Enter') {
            if (tag === 'TEXTAREA') { return; }
            if (callActive()) { return; }
            ev.preventDefault();
            placeCall();
            return;
        }
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
            return;
        }
        if (ev.key >= '0' && ev.key <= '9' || ev.key === '*' || ev.key === '#') {
            appendKey(ev.key);
        }
    });

    loadAccount();
}());
