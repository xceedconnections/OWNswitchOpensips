/* Calls Online spy webphone — register Admin SIP + WebRTC listen to RTPengine subscribe offers. */
(function () {
  'use strict';

  var root = document.getElementById('os-spy-phone');
  if (!root) {
    return;
  }

  var statusEl = document.getElementById('os-spy-status');
  var linkEl = document.getElementById('os-spy-link');
  var timerEl = document.getElementById('os-spy-timer');
  var accountEl = document.getElementById('os-spy-account');
  var connectBtn = document.getElementById('os-spy-connect');
  var hangBtn = document.getElementById('os-spy-hangup');
  var minBtn = document.getElementById('os-spy-min');
  var closeBtn = document.getElementById('os-spy-close');
  var card = document.getElementById('os-spy-card');
  var remoteAudio = document.getElementById('os-spy-remote');
  var csrfEl = root.querySelector('input[name="_csrf"]');
  var credUrl = root.getAttribute('data-cred') || '';
  var answerUrl = root.getAttribute('data-answer') || '';
  var sipDomain = root.getAttribute('data-domain') || '';

  var ua = null;
  var pc = null;
  var registered = false;
  var callStartedAt = 0;
  var timerIv = 0;
  var listening = false;

  function setStatus(text) {
    if (statusEl) statusEl.textContent = text;
  }

  function setLink(state, label) {
    if (linkEl) {
      linkEl.setAttribute('data-state', state);
      linkEl.textContent = label;
    }
  }

  function formatTimer(sec) {
    var m = Math.floor(sec / 60);
    var s = sec % 60;
    return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
  }

  function startTimer() {
    stopTimer();
    callStartedAt = Date.now();
    if (timerEl) timerEl.hidden = false;
    timerIv = window.setInterval(function () {
      if (timerEl) {
        timerEl.textContent = formatTimer(Math.floor((Date.now() - callStartedAt) / 1000));
      }
    }, 1000);
  }

  function stopTimer() {
    if (timerIv) window.clearInterval(timerIv);
    timerIv = 0;
    callStartedAt = 0;
    if (timerEl) {
      timerEl.hidden = true;
      timerEl.textContent = '00:00';
    }
  }

  function stopListen() {
    listening = false;
    if (pc) {
      try { pc.close(); } catch (e) { /* ignore */ }
      pc = null;
    }
    if (remoteAudio) {
      try { remoteAudio.srcObject = null; } catch (e) { /* ignore */ }
    }
    stopTimer();
    if (hangBtn) hangBtn.disabled = true;
    setStatus(registered ? 'Ready — click Spy on a live call' : 'Disconnected');
    setLink(registered ? 'online' : 'offline', registered ? 'Connected' : 'Disconnected');
  }

  function stopUa() {
    stopListen();
    registered = false;
    if (ua) {
      try { ua.stop(); } catch (e) { /* ignore */ }
      ua = null;
    }
  }

  function startUa(cred) {
    if (typeof JsSIP === 'undefined') {
      setStatus('JsSIP failed to load');
      setLink('offline', 'Disconnected');
      return;
    }
    stopUa();
    sipDomain = cred.domain || sipDomain || '';
    if (!cred.webrtc_enabled) {
      setStatus('WebRTC is not ready on this server.');
      setLink('offline', 'Disconnected');
      return;
    }
    if (!sipDomain) {
      setStatus('No SSL domain is set.');
      setLink('offline', 'Disconnected');
      return;
    }
    setLink('connecting', 'Connecting');
    setStatus('Connecting…');
    var socket = new JsSIP.WebSocketInterface(cred.ws_url);
    socket.via_transport = 'WS';
    ua = new JsSIP.UA({
      sockets: [socket],
      uri: 'sip:' + cred.username + '@' + sipDomain,
      password: cred.password,
      authorization_user: cred.username,
      display_name: cred.username,
      register: true,
      register_expires: 300,
      session_timers: false,
      connection_recovery_min_interval: 2,
      connection_recovery_max_interval: 30
    });
    ua.on('registered', function () {
      registered = true;
      setStatus('Ready — click Spy on a live call');
      setLink('online', 'Connected as ' + cred.username);
      if (window.opener) {
        try { window.opener.postMessage({ type: 'os-spy-ready', username: cred.username }, window.location.origin); } catch (e) { /* ignore */ }
      }
      try {
        var raw = sessionStorage.getItem('os_spy_offer');
        if (raw) {
          var offer = JSON.parse(raw);
          if (offer && offer.sdp) {
            startWebRtcListen(offer);
          }
        }
      } catch (e) { /* ignore */ }
    });
    ua.on('unregistered', function () {
      registered = false;
      setStatus('Disconnected');
      setLink('offline', 'Disconnected');
    });
    ua.on('registrationFailed', function (ev) {
      registered = false;
      var cause = ev && ev.cause ? ev.cause : 'failed';
      setStatus('Registration failed: ' + cause);
      setLink('offline', 'Disconnected');
    });
    // Keep INVITE auto-answer as a fallback for classic softphone-style monitor INVITEs.
    ua.on('newRTCSession', function (ev) {
      var s = ev.session;
      if (!s || s.direction !== 'incoming') {
        return;
      }
      stopListen();
      setStatus('Spy invite — answering…');
      setLink('listening', 'Answering');
      try {
        s.answer({
          mediaConstraints: { audio: true, video: false },
          pcConfig: {
            iceServers: [{ urls: 'stun:stun.l.google.com:19302' }],
            iceTransportPolicy: 'all'
          }
        });
      } catch (e) {
        setStatus('Could not answer spy invite');
        return;
      }
      listening = true;
      if (hangBtn) hangBtn.disabled = false;
      if (s.connection) {
        s.connection.addEventListener('track', function (tev) {
          if (remoteAudio && tev.streams && tev.streams[0]) {
            remoteAudio.srcObject = tev.streams[0];
            try { remoteAudio.play(); } catch (e2) { /* ignore */ }
          }
        });
      }
      s.on('accepted', function () {
        setStatus('Listening…');
        setLink('listening', 'Listening');
        startTimer();
      });
      s.on('ended', function () { stopListen(); });
      s.on('failed', function () { stopListen(); });
    });
    ua.start();
  }

  function connect() {
    if (!accountEl || !csrfEl) return;
    setStatus('Loading Admin SIP…');
    setLink('connecting', 'Connecting');
    var body = new FormData();
    body.append('_csrf', csrfEl.value);
    body.append('sip_account_id', accountEl.value);
    fetch(credUrl, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (!data || !data.ok) {
          stopUa();
          setStatus((data && data.error) || 'Cannot use this Admin SIP');
          return;
        }
        startUa(data);
      })
      .catch(function () {
        stopUa();
        setStatus('Could not load Admin SIP credentials');
      });
  }

  function startWebRtcListen(offer) {
    if (!offer || !offer.sdp || !answerUrl || !csrfEl) {
      setStatus('Missing spy offer');
      return;
    }
    stopListen();
    listening = true;
    if (hangBtn) hangBtn.disabled = false;
    setStatus('Attaching spy audio…');
    setLink('listening', 'Listening');
    pc = new RTCPeerConnection({
      iceServers: [{ urls: 'stun:stun.l.google.com:19302' }]
    });
    pc.addEventListener('track', function (ev) {
      if (!remoteAudio) return;
      if (ev.streams && ev.streams[0]) {
        remoteAudio.srcObject = ev.streams[0];
      } else {
        var ms = new MediaStream([ev.track]);
        remoteAudio.srcObject = ms;
      }
      try { remoteAudio.play(); } catch (e) { /* ignore */ }
    });
    pc.addEventListener('connectionstatechange', function () {
      if (!pc) return;
      if (pc.connectionState === 'connected') {
        setStatus('Listening…');
        setLink('listening', 'Listening');
        if (!callStartedAt) startTimer();
      } else if (pc.connectionState === 'failed' || pc.connectionState === 'disconnected' || pc.connectionState === 'closed') {
        if (listening && pc.connectionState !== 'closed') {
          setStatus('Spy media ' + pc.connectionState);
        }
      }
    });

    var remote = { type: 'offer', sdp: String(offer.sdp) };
    pc.setRemoteDescription(remote)
      .then(function () {
        // Listen-only: do not add a mic track.
        return pc.createAnswer({ offerToReceiveAudio: true, offerToReceiveVideo: false });
      })
      .then(function (answer) {
        return pc.setLocalDescription(answer).then(function () { return answer; });
      })
      .then(function (answer) {
        // Wait briefly for ICE gathering so host candidates are included when possible.
        return new Promise(function (resolve) {
          if (pc.iceGatheringState === 'complete') {
            resolve(pc.localDescription || answer);
            return;
          }
          var done = false;
          var finish = function () {
            if (done) return;
            done = true;
            resolve(pc.localDescription || answer);
          };
          pc.addEventListener('icegatheringstatechange', function () {
            if (pc.iceGatheringState === 'complete') finish();
          });
          window.setTimeout(finish, 1200);
        });
      })
      .then(function (local) {
        var body = new FormData();
        body.append('_csrf', csrfEl.value);
        body.append('call_id', offer.call_id || '');
        body.append('to_tag', offer.to_tag || '');
        body.append('sdp', local && local.sdp ? local.sdp : '');
        return fetch(answerUrl, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (res) { return res.json(); });
      })
      .then(function (data) {
        if (!data || !data.ok) {
          setStatus((data && (data.error || data.detail)) || 'Spy answer failed');
          stopListen();
          return;
        }
        try { sessionStorage.removeItem('os_spy_offer'); } catch (e) { /* ignore */ }
        setStatus('Listening…');
        setLink('listening', 'Listening');
        startTimer();
        try { if (remoteAudio) remoteAudio.play(); } catch (e) { /* ignore */ }
      })
      .catch(function (err) {
        setStatus('Spy listen failed: ' + (err && err.message ? err.message : 'error'));
        stopListen();
      });
  }

  if (connectBtn) connectBtn.addEventListener('click', connect);
  if (hangBtn) hangBtn.addEventListener('click', stopListen);
  if (accountEl) accountEl.addEventListener('change', connect);
  if (minBtn && card) {
    minBtn.addEventListener('click', function () {
      card.classList.toggle('is-min');
      minBtn.textContent = card.classList.contains('is-min') ? '□' : '_';
    });
  }
  if (closeBtn) {
    closeBtn.addEventListener('click', function () {
      stopUa();
      window.close();
    });
  }

  window.addEventListener('message', function (ev) {
    if (ev.origin !== window.location.origin) return;
    var data = ev.data || {};
    if (data.type === 'os-spy-hangup') {
      stopListen();
      return;
    }
    if (data.type === 'os-spy-offer' && data.sdp) {
      try { sessionStorage.setItem('os_spy_offer', JSON.stringify(data)); } catch (e) { /* ignore */ }
      startWebRtcListen(data);
    }
  });

  if (accountEl && accountEl.value) {
    connect();
  }
})();
