const connection = document.querySelector('#mqtt-connection');
const empty = document.querySelector('#mqtt-empty');
const table = document.querySelector('#mqtt-table');
const rows = document.querySelector('#mqtt-events');
const form = document.querySelector('#mqtt-event-form');
const topic = document.querySelector('#mqtt-topic');
const payload = document.querySelector('#mqtt-event-payload');
const send = document.querySelector('#mqtt-send-event');
const sendStatus = document.querySelector('#mqtt-event-status');
const local = ['localhost', '127.0.0.1', '[::1]'].includes(location.hostname);
const time = new Intl.DateTimeFormat(document.documentElement.lang, { timeStyle: 'medium' });
send.hidden = !local;
document.querySelector('#mqtt-local-test').hidden = local;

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
const simulationLabels = {
  processing: 'Simulation started',
  simulated: 'Simulation complete',
  cancelled: 'Simulation cancelled',
  interrupted: 'Simulation interrupted',
};
const jogLabels = {
  accepted: 'Jog accepted',
  completed: 'Jog complete',
  cancelled: 'Jog cancelled',
};

function activityLabel(event) {
  if (event.kind === 'simulation') return simulationLabels[event.status];
  if (event.kind === 'jog') return `${jogLabels[event.status]} · ${event.output}`;
  return event.topic ?? eventLabels[event.status];
}

let lastEvents;
let connected = false;
let sending = false;

function renderControls() {
  send.disabled = !local || !connected || sending;
}

function loadSample(destination, sample) {
  topic.value = destination;
  payload.value = JSON.stringify(sample, null, 2);
  sendStatus.textContent = '';
  payload.focus();
}

document.querySelector('#mqtt-dummy-order').addEventListener('click', () =>
  loadSample('fishnship/warehouse/order', { orderId: 900001, fishId: [4, 4, 8] }));
document.querySelector('#mqtt-dummy-status').addEventListener('click', () =>
  loadSample('fishnship/warehouse/status', { orderId: 900001, fishId: [4, 4, 8], status: 'processing' }));

async function publish() {
  sending = true;
  renderControls();
  sendStatus.textContent = 'Sending…';
  try {
    const response = await fetch('/api/warehouse/mqtt/publish', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      signal: AbortSignal.timeout(6000),
      body: JSON.stringify({ topic: topic.value, payload: payload.value }),
    });
    if (response.status === 429) throw new Error('Event limit reached. Try again in a minute.');
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.message ?? `Could not send (HTTP ${response.status}).`);
    sendStatus.textContent = `Broker accepted ${data.topic}.`;
  } catch (error) {
    sendStatus.textContent = error.message;
  } finally {
    sending = false;
    renderControls();
  }
}

form.addEventListener('submit', async event => {
  event.preventDefault();
  if (send.disabled) return;

  try { JSON.parse(payload.value); }
  catch {
    sendStatus.textContent = 'Enter valid JSON.';
    payload.focus();
    return;
  }

  await publish();
});

function showConnection(label, connected) {
  if (connection.textContent !== label) connection.textContent = label;
  connection.toggleAttribute('data-high', connected);
}

function render(snapshot) {
  connected = snapshot.connection === 'connected';
  showConnection(connectionLabels[snapshot.connection] ?? 'Monitor unavailable', connected);
  renderControls();
  document.dispatchEvent(new CustomEvent('warehouse-mqtt-snapshot', { detail: snapshot }));
  empty.textContent = snapshot.connection === 'connected'
    ? 'Listening for warehouse events.'
    : 'Warehouse events will appear when the broker connects.';

  const eventsKey = JSON.stringify(snapshot.events);
  if (eventsKey === lastEvents) return;
  lastEvents = eventsKey;
  const eventRows = snapshot.events.map(event => {
    const row = document.createElement('tr');
    const label = activityLabel(event);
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
    document.dispatchEvent(new CustomEvent('warehouse-mqtt-snapshot', { detail: { connection: 'unavailable', events: [] } }));
    showConnection('Monitor unavailable', false);
    empty.textContent = 'The website could not load warehouse events.';
  }
  setTimeout(refresh, 3000);
}

refresh();
