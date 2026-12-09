const connection = document.querySelector('#mqtt-connection');
const controller = document.querySelector('#mqtt-controller');
const empty = document.querySelector('#mqtt-empty');
const table = document.querySelector('#mqtt-table');
const rows = document.querySelector('#mqtt-events');
const form = document.querySelector('#mqtt-command-form');
const controls = document.querySelector('#mqtt-command-controls');
const fishCount = document.querySelector('#mqtt-fish-count');
const pairingHint = document.querySelector('#mqtt-pair-hint');
const commandStatus = document.querySelector('#mqtt-command-status');
const local = ['localhost', '127.0.0.1', '[::1]'].includes(location.hostname);
const time = new Intl.DateTimeFormat(document.documentElement.lang, { timeStyle: 'medium' });

const connectionLabels = {
  disabled: 'Monitor disabled',
  connecting: 'Connecting…',
  connected: 'Broker connected',
  disconnected: 'Broker disconnected',
};

const eventLabels = {
  received: 'Order received',
  pending: 'Pending',
  processing: 'Processing',
  completed: 'Completed',
  failed: 'Failed',
  cancelled: 'Cancelled',
  shipped: 'Shipped',
  online: 'Controller online',
  offline: 'Controller offline',
};
const diagnosticLabels = {
  ready: 'Controller ready',
  busy: 'Controller busy',
  accepted: 'Test accepted',
  simulated: 'Test complete',
  cancelling: 'Test cancellation accepted',
  cancelled: 'Test cancelled',
  idle: 'No test running',
};

let lastEvents;
let connected = false;
let sending = false;
let pending;

function readBridgeKey() {
  try { return sessionStorage.getItem('fishnship-upload-key'); }
  catch { return null; }
}

function renderControls() {
  const canSend = local || Boolean(readBridgeKey());
  pairingHint.hidden = canSend;
  controls.disabled = !connected || !canSend || sending;
}

form.addEventListener('submit', async event => {
  event.preventDefault();
  const action = event.submitter?.value;
  if (!action || controls.disabled) return;

  sending = true;
  pending = undefined;
  renderControls();
  commandStatus.textContent = 'Sending command…';
  const headers = { 'Content-Type': 'application/json' };
  if (local) headers['X-Lager-Editor'] = '1';
  else headers['X-FishNShip-Key'] = readBridgeKey();
  try {
    const endpoint = local ? '/api/warehouse/mqtt/command' : 'http://localhost:5080/api/usb/warehouse-command';
    const response = await fetch(endpoint, {
      method: 'POST',
      headers,
      signal: AbortSignal.timeout(6000),
      body: JSON.stringify({ action, fishCount: action === 'simulate' ? fishCount.valueAsNumber : null }),
    });
    if (response.status === 403) throw new Error('Pair again under Code and upload.');
    const data = await response.json();
    if (!response.ok) throw new Error(data.message ?? `HTTP ${response.status}`);
    pending = { id: data.id, sentAt: Date.now() };
    commandStatus.textContent = 'Broker received the command. Waiting for the controller…';
  } catch (error) {
    commandStatus.textContent = error instanceof TypeError
      ? 'Could not reach the local tool. Start it and allow local network access.'
      : error.message;
  } finally {
    sending = false;
    renderControls();
  }
});

function showConnection(label, connected) {
  if (connection.textContent !== label) connection.textContent = label;
  connection.toggleAttribute('data-high', connected);
}

function render(snapshot) {
  connected = snapshot.connection === 'connected';
  showConnection(connectionLabels[snapshot.connection] ?? 'Monitor unavailable', connected);
  renderControls();
  controller.textContent = eventLabels[snapshot.controller?.status] ?? 'Controller status unknown';
  empty.textContent = snapshot.connection === 'connected'
    ? 'Listening for warehouse events.'
    : 'Warehouse events will appear when the broker connects.';

  if (pending) {
    const reply = snapshot.events.find(event => event.commandId === pending.id);
    if (reply) {
      commandStatus.textContent = diagnosticLabels[reply.status];
      if (reply.status !== 'accepted') pending = undefined;
    } else if (Date.now() - pending.sentAt > 12000) {
      commandStatus.textContent = 'No controller reply. Check the Portenta’s firmware and MQTT connection.';
      pending = undefined;
    }
  }

  const eventsKey = JSON.stringify(snapshot.events);
  if (eventsKey === lastEvents) return;
  lastEvents = eventsKey;
  const eventRows = snapshot.events.map(event => {
    const row = document.createElement('tr');
    const label = event.kind === 'diagnostic' ? diagnosticLabels[event.status] : eventLabels[event.status];
    for (const value of [
      time.format(new Date(event.receivedAt)),
      event.orderId === null ? '–' : `#${event.orderId}`,
      event.retained ? `${label} (retained)` : label,
      event.fishCount ?? '–',
    ]) {
      const cell = row.insertCell();
      cell.textContent = value;
    }
    return row;
  });
  rows.replaceChildren(...eventRows);
  empty.hidden = eventRows.length > 0;
  table.hidden = eventRows.length === 0;
}

async function refresh() {
  try {
    const response = await fetch('/api/warehouse/mqtt', { signal: AbortSignal.timeout(6000) });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    render(await response.json());
  } catch {
    connected = false;
    renderControls();
    showConnection('Monitor unavailable', false);
    controller.textContent = 'Controller status unknown';
    empty.textContent = 'The website could not load warehouse events.';
  }
  setTimeout(refresh, 3000);
}

refresh();
