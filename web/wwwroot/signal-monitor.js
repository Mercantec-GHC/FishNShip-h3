const digitalPattern = /^DI0=([01])\s+DI1=([01])\s+DI2=([01])\s+DI3=([01])\s+DI4=([01])\s+DI5=([01])\s+DI6=([01])\s+DI7=([01])(?=\s|$)/;
const analogPattern = /^\s+(?:AI|Analog)0=(\d+\.\d+)\s+(?:AI|Analog)1=(\d+\.\d+)\s+(?:AI|Analog)2=(\d+\.\d+)(?=\s|$)(?:\s+ADC0=(\d{1,5})\s+ADC1=(\d{1,5})\s+ADC2=(\d{1,5})(?=\s|$))?/;

export function parseSignalFrame(line) {
  const text = line.trim();
  const digital = digitalPattern.exec(text);
  if (!digital) return null;
  // The sketch can append its own telemetry after the eight digital levels.
  const analog = analogPattern.exec(text.slice(digital[0].length));
  const report = /\s(Q1=[01]\s+Q2=[01](?:\s+Q3=[01]\s+Q4=[01]\s+Q5=[01]\s+Q6=[01]\s+Q7=[01]\s+Q8=[01])?)$/.exec(text);
  const outputs = report ? report[1].split(/\s+/).map(field => Number(field.at(-1))) : null;
  return {
    outputs,
    belt: outputs?.slice(0, 2) ?? null,
    digital: digital.slice(1).map(Number),
    analog: analog ? analog.slice(1, 4).map(Number) : [],
    adc: analog?.[4] === undefined ? [] : analog.slice(4, 7).map(Number),
    timestamp: Date.now(),
  };
}

// Both pages use the same Web Serial connection and frame timeout.
export function createSignalMonitor({ onLines } = {}) {
  const serial = navigator.serial;
  const listeners = new Set();
  let phase = serial ? 'disconnected' : 'unsupported';
  let message = serial ? 'No Arduino connected' : 'Use Chrome or Edge to connect to Arduino via USB.';
  let frame = null;
  let connection = null;
  let lastPort;
  let approved = [];
  let portListVersion = 0;
  let attempt = null;

  function reconnectPort() {
    if (approved.includes(lastPort) && lastPort.connected !== false) return lastPort;
    return approved.length === 1 ? approved[0] : undefined;
  }

  function snapshot() {
    const canChoose = Boolean(serial) && !attempt && !connection;
    return {
      phase, message, frame,
      connected: Boolean(connection),
      canChoose,
      canReconnect: canChoose && Boolean(reconnectPort()),
      canDisconnect: Boolean(connection) && !connection.stopping,
    };
  }

  function publish() {
    const state = snapshot();
    for (const listener of listeners) listener(state);
  }

  function update(nextPhase, nextMessage, nextFrame = null) {
    phase = nextPhase;
    message = nextMessage;
    frame = nextFrame;
    publish();
  }

  async function refreshPorts() {
    const version = ++portListVersion;
    const ports = await serial.getPorts().catch(() => []);
    if (version !== portListVersion) return;
    approved = ports.filter(port => port.connected !== false);
    publish();
  }

  function waitForFrame(link) {
    clearTimeout(link.timer);
    link.timer = setTimeout(() => {
      if (connection !== link || link.stopping) return;
      update('stale', link.receivedSerial
        ? 'USB connected. No new DI0–DI7 readings.'
        : 'No Arduino data. Check the sketch and port.');
    }, 2500);
  }

  async function read(link) {
    const decoder = new TextDecoder();
    let buffer = '';
    let failed = false;
    try {
      while (!link.stopping) {
        const { value, done } = await link.reader.read();
        if (done || link.stopping) break;
        buffer += decoder.decode(value, { stream: true });
        const lines = buffer.split('\n');
        buffer = lines.pop();
        if (buffer.length > 1024) buffer = '';
        if (!lines.length) continue;
        link.receivedSerial = true;
        onLines?.(lines);
        for (const line of lines) {
          if (link.arm) {
            const text = line.trimEnd();
            if (text.endsWith(link.arm.acknowledgement)) link.arm.finish();
            else if (text.includes('[MOTOR] Arm rejected:'))
              link.arm.finish(new Error('The controller did not arm. Check that the motors are idle and MQTT is connected.'));
          }
          const nextFrame = parseSignalFrame(line);
          if (!nextFrame) continue;
          if (nextFrame.outputs) link.outputCount = nextFrame.outputs.length;
          update('live', 'Arduino connected', nextFrame);
          waitForFrame(link);
        }
      }
    } catch {
      failed = !link.stopping;
    } finally {
      clearTimeout(link.timer);
      link.arm?.finish(new Error('The USB connection closed before the controller armed.'));
      link.reader.releaseLock();
      await link.pendingWrite;
      await link.port.close().catch(error => { link.closeError = error; });
      connection = null;
      update(failed || link.closeError ? 'error' : 'disconnected', failed || link.closeError
        ? 'Arduino disconnected. Check the USB port.'
        : 'Arduino disconnected.');
      void refreshPorts();
    }
  }

  async function open(choose) {
    if (!serial || attempt || connection) return;
    const currentAttempt = { cancelled: false };
    attempt = currentAttempt;
    update('opening', 'Opening USB connection…');
    let port;
    let opened = false;
    try {
      port = choose ? await serial.requestPort() : reconnectPort();
      if (!port || currentAttempt.cancelled) {
        update('disconnected', 'No Arduino connected');
        return;
      }
      await port.open({ baudRate: 115200 });
      opened = true;
      if (currentAttempt.cancelled) {
        await port.close();
        update('disconnected', 'Arduino disconnected.');
        return;
      }
      const link = { port, reader: port.readable.getReader(), stopping: false };
      connection = link;
      lastPort = port;
      link.reading = read(link);
      waitForFrame(link);
      update('waiting', 'Waiting for signals from Arduino…');
      if (port.writable) void writeLine(link, 'TELEMETRY ON').catch(() => {});
    } catch (error) {
      if (opened) await port.close().catch(() => {});
      if (error.name === 'NotFoundError' || currentAttempt.cancelled) {
        update('disconnected', 'No Arduino connected');
      } else {
        update('error', 'Could not open the port. Close Serial Monitor and try again.');
      }
    } finally {
      attempt = null;
      publish();
      void refreshPorts();
    }
  }

  function writeLine(link, line) {
    const write = async () => {
      const writer = link.port.writable.getWriter();
      try { await writer.write(new TextEncoder().encode(line + '\n')); }
      finally { writer.releaseLock(); }
    };
    const pending = Promise.resolve(link.pendingWrite).then(write);
    link.pendingWrite = pending.catch(() => {});
    const current = link.pendingWrite;
    return pending.finally(() => { if (link.pendingWrite === current) link.pendingWrite = null; });
  }

  function sendMotor(command) {
    const link = connection;
    if (!link || link.stopping || !link.port.writable) return;
    const count = frame?.outputs?.length ?? link.outputCount ?? 0;
    if (command === 'STOP') {
      link.arm?.finish(new Error('Jog cancelled.'));
    } else if (!count || !/^Q[1-8]$/.test(command) || Number(command[1]) > count || link.pendingWrite || link.arm) {
      return;
    }

    return writeLine(link, (count === 2 ? 'BELT ' : 'MOTOR ') + command);
  }

  async function armMqttJog(output, orderId, signal) {
    const link = connection;
    if (!link || link.stopping || !link.port.writable || frame?.outputs?.length !== 8)
      throw new Error('Connect the Portenta over USB and wait for its eight output readings.');
    if (link.pendingWrite || link.arm)
      throw new Error('Wait for the current USB command to finish.');
    if (!/^Q[1-8]$/.test(output) || !Number.isInteger(orderId) || orderId < 1 || orderId > 2147483647)
      throw new Error('Invalid jog output or order ID.');
    signal.throwIfAborted();

    await new Promise((resolve, reject) => {
      function finish(error) {
        if (link.arm?.finish !== finish) return;
        link.arm = null;
        clearTimeout(timeout);
        signal.removeEventListener('abort', abort);
        if (error) reject(error);
        else resolve();
      }

      const abort = () => finish(signal.reason);
      const timeout = setTimeout(() => finish(new Error('No USB arm acknowledgement. Check the firmware on the Portenta.')), 2000);
      link.arm = { acknowledgement: `[MOTOR] Armed one MQTT jog for order ${orderId} on ${output}`, finish };
      signal.addEventListener('abort', abort, { once: true });
      void writeLine(link, `ARM MQTT ${output} ${orderId}`).catch(finish);
    });
  }

  async function disconnect() {
    if (attempt) attempt.cancelled = true;
    const link = connection;
    if (!link) return;
    if (!link.stopping) {
      const stop = sendMotor('STOP');
      link.stopping = true;
      await stop?.catch(() => {});
      clearTimeout(link.timer);
      update('closing', 'Releasing USB port…');
      await link.reader.cancel().catch(() => {});
    }
    await link.reading;
    if (link.closeError) throw new Error('Could not release the USB port. Reconnect the Arduino.');
  }

  if (serial) {
    serial.addEventListener('connect', refreshPorts);
    serial.addEventListener('disconnect', refreshPorts);
    window.addEventListener('pagehide', () => { void disconnect().catch(() => {}); });
    void refreshPorts();
  }
  return {
    get state() { return snapshot(); },
    subscribe(listener) {
      listeners.add(listener);
      listener(snapshot());
      return () => listeners.delete(listener);
    },
    sendMotor,
    armMqttJog,
    sendBelt: sendMotor,
    connect: () => open(true),
    reconnect: () => open(false),
    disconnect,
  };
}
