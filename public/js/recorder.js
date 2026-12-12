/**
 * DEE MESSAGING - Voice Note Recorder (MediaRecorder API)
 */
window.DeeRecorder = (() => {
  let mediaRecorder = null;
  let audioStream = null;
  let chunks = [];
  let startedAt = 0;
  let timer = null;
  let isCancelled = false;

  function chooseMimeType() {
    const candidates = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
    for (const mime of candidates) {
      if (window.MediaRecorder && MediaRecorder.isTypeSupported(mime)) {
        return mime;
      }
    }
    return '';
  }

  async function start(onTick, onComplete) {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      throw new Error('Microphone recording is not supported in this browser.');
    }

    isCancelled = false;
    chunks = [];
    audioStream = await navigator.mediaDevices.getUserMedia({ audio: true });
    const mimeType = chooseMimeType();
    mediaRecorder = mimeType ? new MediaRecorder(audioStream, { mimeType }) : new MediaRecorder(audioStream);

    mediaRecorder.ondataavailable = (evt) => {
      if (evt.data && evt.data.size > 0) {
        chunks.push(evt.data);
      }
    };

    mediaRecorder.onstop = () => {
      stopTracks();
      clearInterval(timer);
      if (isCancelled) return;

      const durationSec = Math.max(1, Math.round((Date.now() - startedAt) / 1000));
      const finalMime = mediaRecorder.mimeType || 'audio/webm';
      const ext = finalMime.includes('ogg') ? 'ogg' : finalMime.includes('mp4') ? 'm4a' : 'webm';
      const blob = new Blob(chunks, { type: finalMime.split(';')[0] });
      onComplete({ blob, durationSec, filename: `voice-note-${Date.now()}.${ext}` });
    };

    startedAt = Date.now();
    mediaRecorder.start(250);
    onTick('00:00');
    timer = setInterval(() => {
      const secs = Math.floor((Date.now() - startedAt) / 1000);
      const m = String(Math.floor(secs / 60)).padStart(2, '0');
      const s = String(secs % 60).padStart(2, '0');
      onTick(`${m}:${s}`);
    }, 500);
  }

  function stop() {
    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
      mediaRecorder.stop();
    }
  }

  function cancel() {
    isCancelled = true;
    clearInterval(timer);
    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
      mediaRecorder.stop();
    } else {
      stopTracks();
    }
  }

  function stopTracks() {
    if (audioStream) {
      audioStream.getTracks().forEach((t) => t.stop());
      audioStream = null;
    }
  }

  return { start, stop, cancel };
})();
