/**
 * DEE MESSAGING - Real-Time WebSocket Client (Auto-Reconnect + Heartbeat)
 */
window.DeeWS = (() => {
  let socket = null;
  let reconnectTimer = null;
  let heartbeatTimer = null;
  let reconnectDelay = 1200;
  let intentionalClose = false;
  const listeners = new Map();

  function on(eventType, handler) {
    if (!listeners.has(eventType)) {
      listeners.set(eventType, new Set());
    }
    listeners.get(eventType).add(handler);
  }

  function emit(eventType, payload) {
    const handlers = listeners.get(eventType);
    if (handlers) {
      handlers.forEach((fn) => {
        try {
          fn(payload);
        } catch (err) {
          console.error('[DeeWS handler error]', err);
        }
      });
    }
  }

  async function connect() {
    intentionalClose = false;
    clearTimeout(reconnectTimer);

    try {
      const tokenRes = await window.DeeApi.get('/ws-token');
      const wsUrl = tokenRes.ws_url;
      const wsToken = tokenRes.ws_token;

      socket = new WebSocket(wsUrl);

      socket.onopen = () => {
        reconnectDelay = 1200;
        send({ type: 'auth', token: wsToken });
        startHeartbeat();
      };

      socket.onmessage = (evt) => {
        let msg = null;
        try {
          msg = JSON.parse(evt.data);
        } catch {
          return;
        }
        if (!msg || !msg.type) return;

        if (msg.type === 'auth_ok') {
          emit('connected', msg);
        } else if (msg.type === 'force_disconnect') {
          intentionalClose = true;
          window.DeeToast.show(msg.reason || 'Your session was ended.', 'error', 5000);
          setTimeout(() => {
            window.location.href = (window.DEE_BOOT && window.DEE_BOOT.loginUrl) || '/public/login.php';
          }, 1200);
          return;
        }
        emit(msg.type, msg);
      };

      socket.onclose = () => {
        stopHeartbeat();
        emit('disconnected', {});
        if (!intentionalClose) {
          scheduleReconnect();
        }
      };

      socket.onerror = () => {
        // onclose handles reconnect
      };
    } catch {
      emit('disconnected', {});
      scheduleReconnect();
    }
  }

  function scheduleReconnect() {
    clearTimeout(reconnectTimer);
    reconnectTimer = setTimeout(() => {
      reconnectDelay = Math.min(reconnectDelay * 1.6, 15000);
      connect();
    }, reconnectDelay);
  }

  function startHeartbeat() {
    stopHeartbeat();
    heartbeatTimer = setInterval(() => {
      send({ type: 'ping' });
    }, 25000);
  }

  function stopHeartbeat() {
    if (heartbeatTimer) {
      clearInterval(heartbeatTimer);
      heartbeatTimer = null;
    }
  }

  function send(payload) {
    if (socket && socket.readyState === WebSocket.OPEN) {
      socket.send(JSON.stringify(payload));
      return true;
    }
    return false;
  }

  function close() {
    intentionalClose = true;
    stopHeartbeat();
    clearTimeout(reconnectTimer);
    if (socket) socket.close();
  }

  return { connect, send, on, close };
})();
