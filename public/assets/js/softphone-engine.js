/**
 * Hidden WebRTC engine for Ownswitch Windows Softphone.
 * Hosted in WebView2; controlled via chrome.webview postMessage.
 */
(function () {
    'use strict';
    var ua = null;
    var session = null;
    var remoteAudio = null;
    var clientIp = '';
    var forcedCli = '';
    var logEl = document.getElementById('log');

    function log(msg) {
        if (logEl) {
            logEl.textContent = String(msg || '');
        }
        post({ type: 'log', message: String(msg || '') });
    }

    function post(obj) {
        try {
            if (window.chrome && chrome.webview && chrome.webview.postMessage) {
                chrome.webview.postMessage(obj);
            }
        } catch (e) { /* ignore */ }
    }

    function usableIp(v) {
        v = String(v || '').trim();
        if (!v || v.indexOf('127.') === 0 || v === '::1' || v === '0.0.0.0') {
            return '';
        }
        return v;
    }

    function ensureAudio() {
        if (!remoteAudio) {
            remoteAudio = document.createElement('audio');
            remoteAudio.autoplay = true;
            remoteAudio.playsInline = true;
            document.body.appendChild(remoteAudio);
        }
        return remoteAudio;
    }

    function attachRemote(pc) {
        if (!pc) return;
        var audio = ensureAudio();
        pc.ontrack = function (ev) {
            if (ev.streams && ev.streams[0]) {
                audio.srcObject = ev.streams[0];
            }
        };
        pc.getReceivers().forEach(function (r) {
            if (r.track && r.track.kind === 'audio') {
                try {
                    audio.srcObject = new MediaStream([r.track]);
                } catch (e) { /* ignore */ }
            }
        });
    }

    function stopUa() {
        try {
            if (session) {
                session.terminate();
            }
        } catch (e) { /* ignore */ }
        session = null;
        try {
            if (ua) {
                ua.stop();
            }
        } catch (e) { /* ignore */ }
        ua = null;
        post({ type: 'status', state: 'offline', label: 'Disconnected' });
    }

    function startUa(cred) {
        stopUa();
        if (typeof JsSIP === 'undefined') {
            post({ type: 'error', message: 'JsSIP not loaded' });
            return;
        }
        if (!cred || !cred.webrtc_enabled) {
            post({ type: 'error', message: 'WebRTC is not ready on the switch' });
            return;
        }
        clientIp = usableIp(cred.client_ip);
        forcedCli = cred.cli_forced && cred.caller_id ? String(cred.caller_id) : '';
        var socket = new JsSIP.WebSocketInterface(cred.ws_url);
        socket.via_transport = 'WS';
        var displayName = forcedCli !== '' ? forcedCli : cred.username;
        ua = new JsSIP.UA({
            sockets: [socket],
            uri: 'sip:' + cred.username + '@' + cred.domain,
            password: cred.password,
            authorization_user: cred.username,
            display_name: displayName,
            register: true,
            register_expires: 300,
            session_timers: false
        });
        ua.on('connected', function () {
            post({ type: 'status', state: 'connecting', label: 'Connected' });
        });
        ua.on('disconnected', function () {
            post({ type: 'status', state: 'offline', label: 'Disconnected' });
            post({ type: 'notify', kind: 'registration', title: 'Ownswitch', message: 'SIP disconnected' });
        });
        ua.on('registered', function () {
            post({ type: 'status', state: 'online', label: 'Registered' });
            post({ type: 'notify', kind: 'registration', title: 'Ownswitch', message: 'Registered as ' + cred.username });
        });
        ua.on('unregistered', function () {
            post({ type: 'status', state: 'offline', label: 'Unregistered' });
        });
        ua.on('registrationFailed', function (e) {
            var cause = (e && e.cause) ? e.cause : 'registration failed';
            post({ type: 'status', state: 'offline', label: 'Register failed' });
            post({ type: 'error', message: String(cause) });
        });
        ua.on('newRTCSession', function (data) {
            var s = data.session;
            if (data.originator === 'remote') {
                session = s;
                wireSession(s);
                post({ type: 'incoming', from: (s.remote_identity && s.remote_identity.uri)
                    ? String(s.remote_identity.uri.user || s.remote_identity.uri)
                    : 'unknown' });
                post({ type: 'notify', kind: 'incoming', title: 'Incoming call', message: 'Incoming call' });
                post({ type: 'status', state: 'ringing', label: 'Incoming' });
            }
        });
        ua.start();
        log('UA started for ' + cred.username);
    }

    function wireSession(s) {
        s.on('progress', function () {
            post({ type: 'status', state: 'calling', label: 'Ringing' });
        });
        s.on('accepted', function () {
            post({ type: 'status', state: 'online', label: 'In call' });
            if (s.connection) attachRemote(s.connection);
        });
        s.on('confirmed', function () {
            post({ type: 'status', state: 'online', label: 'In call' });
            if (s.connection) attachRemote(s.connection);
        });
        s.on('ended', function () {
            post({ type: 'status', state: 'online', label: 'Registered' });
            post({ type: 'callEnded', reason: 'ended' });
            session = null;
        });
        s.on('failed', function (e) {
            var cause = (e && e.cause) ? e.cause : 'failed';
            post({ type: 'status', state: 'online', label: 'Registered' });
            post({ type: 'callEnded', reason: String(cause) });
            post({ type: 'notify', kind: 'missed', title: 'Call failed', message: String(cause) });
            session = null;
        });
        s.on('peerconnection', function (ev) {
            attachRemote(ev.peerconnection || s.connection);
        });
    }

    function dial(dest) {
        dest = String(dest || '').replace(/[^\d+*#]/g, '');
        if (!ua || !dest) {
            post({ type: 'error', message: 'Not ready to dial' });
            return;
        }
        if (session) {
            post({ type: 'error', message: 'Already in a call' });
            return;
        }
        var headers = [];
        if (forcedCli !== '') {
            headers.push('X-Ownswitch-Cli: ' + forcedCli);
            headers.push('P-Preferred-Identity: <sip:' + forcedCli + '@' + ua.configuration.uri.host + '>');
        }
        if (clientIp !== '') {
            headers.push('X-Ownswitch-Client-IP: ' + clientIp);
        }
        var domain = ua.configuration.uri.host;
        session = ua.call('sip:' + dest + '@' + domain, {
            extraHeaders: headers,
            mediaConstraints: { audio: true, video: false },
            pcConfig: {
                iceServers: [{ urls: 'stun:stun.l.google.com:19302' }],
                iceTransportPolicy: 'all'
            },
            rtcOfferConstraints: { offerToReceiveAudio: true, offerToReceiveVideo: false }
        });
        wireSession(session);
        if (session.connection) attachRemote(session.connection);
        post({ type: 'status', state: 'calling', label: 'Calling' });
    }

    function hangup() {
        try {
            if (session) session.terminate();
        } catch (e) { /* ignore */ }
        session = null;
    }

    function answer() {
        if (!session) return;
        session.answer({
            mediaConstraints: { audio: true, video: false },
            pcConfig: { iceServers: [{ urls: 'stun:stun.l.google.com:19302' }] }
        });
    }

    function mute(on) {
        if (!session || !session.connection) return;
        session.connection.getSenders().forEach(function (sender) {
            if (sender.track && sender.track.kind === 'audio') {
                sender.track.enabled = !on;
            }
        });
        post({ type: 'muted', muted: !!on });
    }

    function onHostMessage(raw) {
        var msg = raw;
        try {
            if (typeof raw === 'string') msg = JSON.parse(raw);
        } catch (e) {
            return;
        }
        if (!msg || !msg.cmd) return;
        switch (msg.cmd) {
            case 'start':
                startUa(msg.credentials || {});
                break;
            case 'stop':
                stopUa();
                break;
            case 'dial':
                dial(msg.number);
                break;
            case 'hangup':
                hangup();
                break;
            case 'answer':
                answer();
                break;
            case 'mute':
                mute(!!msg.on);
                break;
            default:
                break;
        }
    }

    if (window.chrome && chrome.webview) {
        chrome.webview.addEventListener('message', function (ev) {
            onHostMessage(ev.data);
        });
    }
    window.ownswitchEngine = { startUa: startUa, dial: dial, hangup: hangup, answer: answer, mute: mute, stopUa: stopUa };
    post({ type: 'ready' });
    log('Engine ready');
})();
