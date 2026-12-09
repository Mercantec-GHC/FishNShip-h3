export function mountWarehouseMachine(monitor) {
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(location.hostname);
  if (!local) return;

  const panel = document.querySelector('#mqtt-machine');
  const usb = document.querySelector('#mqtt-machine-usb');
  const inputs = document.querySelector('#mqtt-machine-inputs');
  const status = document.querySelector('#mqtt-machine-status');
  const buttons = [...panel.querySelectorAll('[data-mqtt-jog]')];
  const stop = document.querySelector('#mqtt-stop-all');
  let brokerConnected = document.querySelector('#mqtt-connection').hasAttribute('data-high');
  let active;
  let stopping = false;
  panel.hidden = false;

  function render() {
    const state = monitor.state;
    const frame = state.frame;
    const idle = frame?.outputs?.length === 8 && frame.outputs.every(value => value === 0);
    for (const button of buttons) {
      button.disabled = !brokerConnected || !state.canDisconnect || !idle || Boolean(active) || stopping;
      button.toggleAttribute('data-active', active?.output === button.dataset.mqttJog);
    }
    stop.disabled = !state.canDisconnect || stopping;
    const connection = state.message;
    if (usb.textContent !== connection) usb.textContent = connection;
    const high = frame?.digital.flatMap((value, index) => value ? [`DI${index}`] : []) ?? [];
    const analog = frame?.analog.map((value, index) => `AI${index} ${value.toFixed(3)} V`) ?? [];
    const reading = frame ? [`High inputs: ${high.join(', ') || 'none'}`, ...analog].join(' · ') : 'No input readings';
    if (inputs.textContent !== reading) inputs.textContent = reading;
  }

  function finish(message, error = false) {
    if (active) clearTimeout(active.timer);
    active = undefined;
    status.textContent = message;
    status.toggleAttribute('data-error', error);
    render();
  }

  async function stopThroughUsb(message, error = false) {
    if (stopping) return;
    stopping = true;
    active?.controller.abort();
    finish(message, error);
    try {
      const request = monitor.sendMotor('STOP');
      if (!request) throw new Error('USB is disconnected. The controller will time out the jog.');
      await request;
    } catch (failure) {
      status.textContent = failure.message;
      status.setAttribute('data-error', '');
    } finally {
      stopping = false;
      render();
    }
  }

  async function jog(button) {
    if (button.disabled) return;
    const output = button.dataset.mqttJog;
    const orderId = 1000000000 + (crypto.getRandomValues(new Uint32Array(1))[0] % 1000000000);
    const controller = new AbortController();
    const action = { output, orderId, controller };
    active = action;
    status.textContent = `Arming ${output} over USB…`;
    status.removeAttribute('data-error');
    render();

    try {
      await monitor.armMqttJog(output, orderId, controller.signal);
      controller.signal.throwIfAborted();
      status.textContent = `Sending MQTT jog to ${output}…`;
      const response = await fetch('/api/warehouse/mqtt/jog', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        signal: AbortSignal.any([controller.signal, AbortSignal.timeout(6000)]),
        body: JSON.stringify({ orderId, output }),
      });
      if (!response.ok) {
        const error = await response.json().catch(() => ({}));
        throw new Error(error.message ?? `MQTT jog request failed (HTTP ${response.status}).`);
      }

      if (active !== action) return;
      if (!action.accepted) status.textContent = `Waiting for the controller · ${output}`;
      action.timer = setTimeout(() => {
        if (active === action) void stopThroughUsb(`No completion from ${output}. STOP sent over USB.`, true);
      }, 8000);
    } catch (error) {
      if (active === action) await stopThroughUsb(error.message, true);
    }
  }

  for (const button of buttons) button.addEventListener('click', () => { void jog(button); });
  stop.addEventListener('click', () => { void stopThroughUsb('STOP sent over USB.'); });

  monitor.subscribe(state => {
    if (active && !state.canDisconnect) {
      active.controller.abort();
      finish('USB disconnected. The controller will time out the jog.', true);
    } else {
      render();
    }
  });

  document.addEventListener('warehouse-mqtt-snapshot', ({ detail }) => {
    brokerConnected = detail.connection === 'connected';
    if (active && !brokerConnected) {
      void stopThroughUsb('MQTT disconnected. STOP sent over USB.', true);
      return;
    }
    if (active) {
      const event = detail.events.find(entry =>
        entry.kind === 'jog' && entry.orderId === active.orderId && entry.output === active.output);
      if (event?.status === 'completed') finish(`Jog complete · ${event.output}`);
      else if (event?.status === 'cancelled') finish(`Jog cancelled · ${event.output}`, true);
      else if (event?.status === 'accepted' && !active.accepted) {
        active.accepted = true;
        status.textContent = `Controller accepted ${event.output}.`;
      }
    }
    render();
  });
  window.addEventListener('pagehide', () => active?.controller.abort());
}
