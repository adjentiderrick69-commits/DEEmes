/**
 * DEE MESSAGING - Real WebRTC Voice & Video Calling Engine
 * Uses WebSocket signaling, configurable STUN/TURN ICE servers, camera switch, mute, and live timer.
 */
window.DeeCall = (() => {
  let pc = null;
  let localStream = null;
  let remoteStream = null;
  let iceServers = [{ urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302'] }];

  let activeCall = null; // { call_uuid, conversation_id, peer, call_type, isCaller, status }
  let pendingIceCandidates = [];
  let isMicMuted = false;
  let isCamOff = false;
  let currentFacingMode = 'user';
  let timerInterval = null;
  let callSeconds = 0;
  let ringtoneCtx = null;
  let ringtoneInterval = null;

  const $ = (id) => document.getElementById(id);

  async function init() {
    try {
      const cfg = await window.DeeApi.get('/calls/ice-config');
      if (Array.isArray(cfg.ice_servers) && cfg.ice_servers.length) {
        iceServers = cfg.ice_servers;
      }
    } catch {
      // keep default Google STUN fallback
    }

    // Bind UI controls
    $('btnAcceptCall')?.addEventListener('click', acceptIncomingCall);
    $('btnRejectCall')?.addEventListener('click', rejectIncomingCall);
    $('btnEndCall')?.addEventListener('click', () => endCall('ended', true));
    $('btnToggleMic')?.addEventListener('click', toggleMic);
    $('btnToggleCam')?.addEventListener('click', toggleCamera);
    $('btnSwitchCam')?.addEventListener('click', switchCamera);

    // Bind WebSocket signaling events
    window.DeeWS.on('incoming_call', handleIncomingCall);
    window.DeeWS.on('call_ringing', () => updateCallStatusText('Ringing...'));
    window.DeeWS.on('call_accept', handleCallAcceptedByPeer);
    window.DeeWS.on('call_reject', () => {
      window.DeeToast.show('Call was declined.', 'info');
      cleanupCall('rejected', false);
    });
    window.DeeWS.on('call_busy', () => {
      window.DeeToast.show('User is currently on another call.', 'info');
      cleanupCall('busy', false);
    });
    window.DeeWS.on('call_unavailable', (d) => {
      window.DeeToast.show(d.reason || 'User is unavailable right now.', 'error');
      cleanupCall('missed', false);
    });
    window.DeeWS.on('call_offer', handleRemoteOffer);
    window.DeeWS.on('call_answer', handleRemoteAnswer);
    window.DeeWS.on('call_ice_candidate', handleRemoteIce);
    window.DeeWS.on('call_end', () => {
      window.DeeToast.show('Call ended.', 'info');
      cleanupCall('ended', false);
    });
    window.DeeWS.on('call_media_state', (d) => {
      if (activeCall && d.call_uuid === activeCall.call_uuid) {
        if (d.camera_off) {
          $('callRemoteStatusNote').textContent = 'Camera turned off';
        } else if (d.muted) {
          $('callRemoteStatusNote').textContent = 'Microphone muted';
        } else {
          $('callRemoteStatusNote').textContent = '';
        }
      }
    });
  }

  async function startCall(conversationId, peer, callType = 'voice') {
    if (activeCall) {
      window.DeeToast.show('You are already in an active call.', 'error');
      return;
    }

    try {
      await acquireMedia(callType, 'user');
    } catch (err) {
      window.DeeToast.show('Camera/microphone permission denied or unavailable: ' + err.message, 'error', 5000);
      return;
    }

    try {
      const res = await window.DeeApi.post('/calls/start', {
        conversation_id: conversationId,
        call_type: callType,
      });

      activeCall = {
        call_uuid: res.call.call_uuid,
        conversation_id: conversationId,
        peer,
        call_type: callType,
        isCaller: true,
        status: 'ringing',
      };

      showCallOverlay('outgoing');
      startRingtone(false);

      const sent = window.DeeWS.send({
        type: 'call_initiate',
        call_uuid: activeCall.call_uuid,
        conversation_id: conversationId,
        callee_id: peer.id,
        call_type: callType,
      });

      if (!sent) {
        window.DeeToast.show('Real-time signaling server is disconnected. Start websocket/server.php.', 'error', 5000);
        await cleanupCall('failed', false);
      }
    } catch (err) {
      stopLocalMedia();
      window.DeeToast.show(err.message || 'Unable to start call.', 'error');
    }
  }

  function handleIncomingCall(data) {
    if (activeCall) {
      window.DeeWS.send({
        type: 'call_reject',
        call_uuid: data.call_uuid,
        target_user_id: data.caller.id,
      });
      return;
    }

    activeCall = {
      call_uuid: data.call_uuid,
      conversation_id: data.conversation_id,
      peer: data.caller,
      call_type: data.call_type || 'voice',
      isCaller: false,
      status: 'incoming',
    };

    showCallOverlay('incoming');
    startRingtone(true);
  }

  async function acceptIncomingCall() {
    if (!activeCall || activeCall.status !== 'incoming') return;
    stopRingtone();

    try {
      await acquireMedia(activeCall.call_type, 'user');
    } catch (err) {
      window.DeeToast.show('Unable to access microphone/camera: ' + err.message, 'error', 5000);
      rejectIncomingCall();
      return;
    }

    activeCall.status = 'connecting';
    showCallOverlay('active');
    updateCallStatusText('Connecting...');

    createPeerConnection();
    window.DeeWS.send({
      type: 'call_accept',
      call_uuid: activeCall.call_uuid,
      target_user_id: activeCall.peer.id,
    });

    window.DeeApi.post('/calls/status', {
      call_uuid: activeCall.call_uuid,
      status: 'ongoing',
    }).catch(() => {});
  }

  function rejectIncomingCall() {
    if (!activeCall) return;
    stopRingtone();
    window.DeeWS.send({
      type: 'call_reject',
      call_uuid: activeCall.call_uuid,
      target_user_id: activeCall.peer.id,
    });
    cleanupCall('rejected', true);
  }

  async function handleCallAcceptedByPeer(data) {
    if (!activeCall || data.call_uuid !== activeCall.call_uuid) return;
    stopRingtone();
    activeCall.status = 'connecting';
    showCallOverlay('active');
    updateCallStatusText('Connecting...');

    createPeerConnection();

    try {
      const offer = await pc.createOffer({
        offerToReceiveAudio: true,
        offerToReceiveVideo: activeCall.call_type === 'video',
      });
      await pc.setLocalDescription(offer);

      window.DeeWS.send({
        type: 'call_offer',
        call_uuid: activeCall.call_uuid,
        target_user_id: activeCall.peer.id,
        sdp: offer,
      });
    } catch (err) {
      window.DeeToast.show('WebRTC offer error: ' + err.message, 'error');
      endCall('failed', true);
    }
  }

  async function handleRemoteOffer(data) {
    if (!activeCall || data.call_uuid !== activeCall.call_uuid) return;
    if (!pc) createPeerConnection();

    try {
      await pc.setRemoteDescription(new RTCSessionDescription(data.sdp));
      await flushPendingIce();
      const answer = await pc.createAnswer();
      await pc.setLocalDescription(answer);

      window.DeeWS.send({
        type: 'call_answer',
        call_uuid: activeCall.call_uuid,
        target_user_id: activeCall.peer.id,
        sdp: answer,
      });
    } catch (err) {
      window.DeeToast.show('WebRTC answer error: ' + err.message, 'error');
      endCall('failed', true);
    }
  }

  async function handleRemoteAnswer(data) {
    if (!activeCall || !pc || data.call_uuid !== activeCall.call_uuid) return;
    try {
      await pc.setRemoteDescription(new RTCSessionDescription(data.sdp));
      await flushPendingIce();
    } catch (err) {
      console.error('[WebRTC remote answer error]', err);
    }
  }

  async function handleRemoteIce(data) {
    if (!activeCall || data.call_uuid !== activeCall.call_uuid || !data.candidate) return;
    try {
      if (pc && pc.remoteDescription) {
        await pc.addIceCandidate(new RTCIceCandidate(data.candidate));
      } else {
        pendingIceCandidates.push(data.candidate);
      }
    } catch (err) {
      console.error('[WebRTC ICE error]', err);
    }
  }

  async function flushPendingIce() {
    while (pendingIceCandidates.length && pc && pc.remoteDescription) {
      const cand = pendingIceCandidates.shift();
      try {
        await pc.addIceCandidate(new RTCIceCandidate(cand));
      } catch {
        // ignore stale candidate
      }
    }
  }

  function createPeerConnection() {
    if (pc) {
      pc.close();
      pc = null;
    }

    pc = new RTCPeerConnection({ iceServers });
    remoteStream = new MediaStream();

    const remoteVideo = $('remoteVideo');
    const remoteAudio = $('remoteAudio');
    if (remoteVideo) remoteVideo.srcObject = remoteStream;
    if (remoteAudio) remoteAudio.srcObject = remoteStream;

    if (localStream) {
      localStream.getTracks().forEach((track) => pc.addTrack(track, localStream));
    }

    pc.ontrack = (event) => {
      event.streams[0]?.getTracks().forEach((track) => {
        if (!remoteStream.getTracks().some((t) => t.id === track.id)) {
          remoteStream.addTrack(track);
        }
      });
      if (activeCall?.call_type === 'video' && remoteVideo) {
        remoteVideo.classList.remove('hidden');
        $('callAvatarStage')?.classList.add('hidden');
      }
    };

    pc.onicecandidate = (event) => {
      if (event.candidate && activeCall) {
        window.DeeWS.send({
          type: 'call_ice_candidate',
          call_uuid: activeCall.call_uuid,
          target_user_id: activeCall.peer.id,
          candidate: event.candidate,
        });
      }
    };

    pc.onconnectionstatechange = () => {
      if (!pc) return;
      if (pc.connectionState === 'connected') {
        activeCall.status = 'ongoing';
        startCallTimer();
      } else if (pc.connectionState === 'failed' || pc.connectionState === 'disconnected') {
        updateCallStatusText('Reconnecting...');
      }
    };
  }

  async function acquireMedia(callType, facingMode = 'user') {
    currentFacingMode = facingMode;
    isMicMuted = false;
    isCamOff = callType !== 'video';

    const constraints = {
      audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
      video: callType === 'video' ? { facingMode, width: { ideal: 1280 }, height: { ideal: 720 } } : false,
    };

    localStream = await navigator.mediaDevices.getUserMedia(constraints);
    const localVideo = $('localVideo');
    if (localVideo) {
      localVideo.srcObject = callType === 'video' ? localStream : null;
      localVideo.classList.toggle('hidden', callType !== 'video');
    }
  }

  function toggleMic() {
    if (!localStream) return;
    isMicMuted = !isMicMuted;
    localStream.getAudioTracks().forEach((t) => (t.enabled = !isMicMuted));
    $('btnToggleMic')?.classList.toggle('muted', isMicMuted);
    broadcastMediaState();
  }

  function toggleCamera() {
    if (!localStream || activeCall?.call_type !== 'video') return;
    isCamOff = !isCamOff;
    localStream.getVideoTracks().forEach((t) => (t.enabled = !isCamOff));
    $('btnToggleCam')?.classList.toggle('muted', isCamOff);
    $('localVideo')?.classList.toggle('hidden', isCamOff);
    broadcastMediaState();
  }

  async function switchCamera() {
    if (!localStream || !pc || activeCall?.call_type !== 'video') return;
    const nextFacing = currentFacingMode === 'user' ? 'environment' : 'user';
    try {
      const newStream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: nextFacing } },
        audio: false,
      });
      const newTrack = newStream.getVideoTracks()[0];
      if (!newTrack) return;

      const sender = pc.getSenders().find((s) => s.track && s.track.kind === 'video');
      if (sender) {
        await sender.replaceTrack(newTrack);
      }

      localStream.getVideoTracks().forEach((t) => {
        t.stop();
        localStream.removeTrack(t);
      });
      localStream.addTrack(newTrack);
      currentFacingMode = nextFacing;
      if ($('localVideo')) $('localVideo').srcObject = localStream;
      window.DeeToast.show(`Switched to ${nextFacing === 'user' ? 'front' : 'rear'} camera.`, 'info', 2000);
    } catch {
      window.DeeToast.show('Unable to switch camera on this device.', 'error');
    }
  }

  function broadcastMediaState() {
    if (!activeCall) return;
    window.DeeWS.send({
      type: 'call_media_state',
      call_uuid: activeCall.call_uuid,
      target_user_id: activeCall.peer.id,
      muted: isMicMuted,
      camera_off: isCamOff,
    });
  }

  function endCall(status = 'ended', notifyPeer = true) {
    if (activeCall && notifyPeer) {
      window.DeeWS.send({
        type: 'call_end',
        call_uuid: activeCall.call_uuid,
        target_user_id: activeCall.peer.id,
      });
    }
    cleanupCall(status, true);
  }

  async function cleanupCall(finalStatus = 'ended', reportToApi = true) {
    stopRingtone();
    stopCallTimer();

    const finished = activeCall;
    activeCall = null;
    pendingIceCandidates = [];

    if (pc) {
      pc.onicecandidate = null;
      pc.ontrack = null;
      pc.close();
      pc = null;
    }

    stopLocalMedia();
    remoteStream = null;

    $('callOverlay')?.classList.add('hidden');
    if ($('remoteVideo')) {
      $('remoteVideo').srcObject = null;
      $('remoteVideo').classList.add('hidden');
    }
    if ($('localVideo')) {
      $('localVideo').srcObject = null;
      $('localVideo').classList.add('hidden');
    }
    if ($('remoteAudio')) $('remoteAudio').srcObject = null;
    $('btnToggleMic')?.classList.remove('muted');
    $('btnToggleCam')?.classList.remove('muted');

    if (finished && reportToApi) {
      try {
        await window.DeeApi.post('/calls/status', {
          call_uuid: finished.call_uuid,
          status: finalStatus,
        });
      } catch {
        // ignore cleanup report error
      }
    }
  }

  function stopLocalMedia() {
    if (localStream) {
      localStream.getTracks().forEach((t) => t.stop());
      localStream = null;
    }
  }

  function showCallOverlay(mode) {
    const overlay = $('callOverlay');
    if (!overlay || !activeCall) return;

    overlay.classList.remove('hidden');
    $('callPeerName').textContent = activeCall.peer.display_name || 'User';
    $('callRemoteStatusNote').textContent = '';

    const avatarEl = $('callPeerAvatar');
    if (activeCall.peer.avatar_url) {
      avatarEl.innerHTML = `<img src="${window.escHtml(activeCall.peer.avatar_url)}" alt="">`;
    } else {
      avatarEl.textContent = (activeCall.peer.display_name || 'D').charAt(0).toUpperCase();
    }

    $('callAvatarStage')?.classList.remove('hidden');

    const isVideo = activeCall.call_type === 'video';
    $('btnToggleCam')?.classList.toggle('hidden', !isVideo || mode === 'incoming');
    $('btnSwitchCam')?.classList.toggle('hidden', !isVideo || mode === 'incoming');
    $('btnToggleMic')?.classList.toggle('hidden', mode === 'incoming');
    $('btnAcceptCall')?.classList.toggle('hidden', mode !== 'incoming');
    $('btnRejectCall')?.classList.toggle('hidden', mode !== 'incoming');
    $('btnEndCall')?.classList.toggle('hidden', mode === 'incoming');

    if (mode === 'incoming') {
      updateCallStatusText(`Incoming ${isVideo ? 'Video' : 'Voice'} Call...`);
    } else if (mode === 'outgoing') {
      updateCallStatusText(`Calling (${isVideo ? 'Video' : 'Voice'})...`);
    }
  }

  function updateCallStatusText(text) {
    const el = $('callStatusText');
    if (el) el.textContent = text;
  }

  function startCallTimer() {
    stopCallTimer();
    callSeconds = 0;
    updateCallStatusText('00:00');
    timerInterval = setInterval(() => {
      callSeconds++;
      const mins = String(Math.floor(callSeconds / 60)).padStart(2, '0');
      const secs = String(callSeconds % 60).padStart(2, '0');
      updateCallStatusText(`${mins}:${secs}`);
    }, 1000);
  }

  function stopCallTimer() {
    if (timerInterval) {
      clearInterval(timerInterval);
      timerInterval = null;
    }
  }

  function startRingtone(isIncoming) {
    stopRingtone();
    try {
      const AudioCtx = window.AudioContext || window.webkitAudioContext;
      if (!AudioCtx) return;
      ringtoneCtx = new AudioCtx();
      const playTone = () => {
        if (!ringtoneCtx) return;
        const osc = ringtoneCtx.createOscillator();
        const gain = ringtoneCtx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(isIncoming ? 523.25 : 440, ringtoneCtx.currentTime);
        if (isIncoming) {
          osc.frequency.setValueAtTime(659.25, ringtoneCtx.currentTime + 0.16);
        }
        gain.gain.setValueAtTime(0.06, ringtoneCtx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ringtoneCtx.currentTime + 0.45);
        osc.connect(gain);
        gain.connect(ringtoneCtx.destination);
        osc.start();
        osc.stop(ringtoneCtx.currentTime + 0.46);
      };
      playTone();
      ringtoneInterval = setInterval(playTone, 2200);
    } catch {
      // Browser autoplay policy may suppress ringtone until interaction
    }
  }

  function stopRingtone() {
    if (ringtoneInterval) {
      clearInterval(ringtoneInterval);
      ringtoneInterval = null;
    }
    if (ringtoneCtx) {
      ringtoneCtx.close().catch(() => {});
      ringtoneCtx = null;
    }
  }

  return { init, startCall };
})();
