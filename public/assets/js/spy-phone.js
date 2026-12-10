/* Calls Online spy webphone — register Admin SIP, auto-answer listen INVITEs. */
(function () {
  'use strict';

  var root = document.getElementById('os-spy-phone');
  if (!root || typeof JsSIP === 'undefined') {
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
  var sipDomain = root.getAttribute('data-domain') || '';

  var ua = null;
  var session = null;
  var registered = false;
  var callStartedAt = 0;
  var timerIv = 0;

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

  function attachRemote(pc) {
    if (!pc || !remoteAudio) return;
    pc.addEventListener('track', function (ev) {
      if (ev.streams && ev.streams[0]) {
        remoteAudio.srcObject = ev.streams[0];
      }
    });
    var receivers = pc.getReceivers ? pc.getReceivers() : [];
    var stream = new MediaStream();
    receivers.forEach(function (r) {
      if (r.track) stream.addTrack(r.track);
    });
    if (stream.getTracks().length) {
      remoteAudio.srcObject = stream;
    }
  }

  function hangupSession() {
    if (session) {
      try { session.terminate(); } catch (e) { /* ignore */ }
      session = null;
    }
    stopTimer();
    if (hangBtn) hangBtn.disabled = true;
    setStatus(registered ? 'Ready — click Spy on a live call' : 'Disconnected');
    setLink(registered ? 'online' : 'offline', registered ? 'Connected' : 'Disconnected');
  }

  function bindSession(s) {
    session = s;
    if (hangBtn) hangBtn.disabled = false;
    if (s.connection) attachRemote(s.connection);
    s.on('peerconnection', function (ev) {
      attachRemote(ev.peerconnection || s.connection);
    });
    s.on('accepted', function () {
      setStatus('Listening…');
      setLink('listening', 'Listening');
      startTimer();
      try { if (remoteAudio) remoteAudio.play(); } catch (e) { /* ignore */ }
    });
    s.on('confirmed', function () {
      setStatus('Listening…');
      setLink('listening', 'Listening');
      if (!callStartedAt) startTimer();
      try { if (remoteAudio) remoteAudio.play(); } catch (e) { /* ignore */ }
    });
    s.on('ended', function () {
      if (session === s) session = null;
      stopTimer();
      if (hangBtn) hangBtn.disabled = true;
      setStatus(registered ? 'Ready — click Spy on a live call' : 'Call ended');
      setLink(registered ? 'online' : 'offline', registered ? 'Connected' : 'Disconnected');
    });
    s.on('failed', function (ev) {
      if (session === s) session = null;
      stopTimer();
      if (hangBtn) hangBtn.disabled = true;
      var cause = ev && ev.cause ? ev.cause : 'failed';
      setStatus('Listen failed: ' + cause);
      setLink(registered ? 'online' : 'offline', registered ? 'Connected' : 'Disconnected');
    });
  }

  function stopUa() {
    hangupSession();
    registered = false;
    if (ua) {
      try { ua.stop(); } catch (e) { /* ignore */ }
      ua = null;
    }
  }

  function startUa(cred) {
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
    ua.on('newRTCSession', function (ev) {
      var s = ev.session;
      if (!s || s.direction !== 'incoming') {
        return;
      }
      // One listen at a time.
      if (session && session !== s) {
        try { session.terminate(); } catch (e) { /* ignore */ }
      }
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
      bindSession(s);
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

  if (connectBtn) connectBtn.addEventListener('click', connect);
  if (hangBtn) hangBtn.addEventListener('click', hangupSession);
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
      hangupSession();
    }
  });

  // Auto-connect when an Admin SIP is selected.
  if (accountEl && accountEl.value) {
    connect();
  }
})();
