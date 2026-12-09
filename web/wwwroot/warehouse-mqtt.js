const connection = document.querySelector('#mqtt-connection');
const empty = document.querySelector('#mqtt-empty');
const table = document.querySelector('#mqtt-table');
const rows = document.querySelector('#mqtt-events');
const form = document.querySelector('#mqtt-event-form');
const eventName = document.querySelector('#mqtt-event-name');
const payload = document.querySelector('#mqtt-event-payload');
const send = document.querySelector('#mqtt-send-event');
const sendStatus = document.querySelector('#mqtt-event-status');
const deviceTest = document.querySelector('#mqtt-send-test-order');
const deviceTestStatus = document.querySelector('#mqtt-test-status');
const local = ['localhost', '127.0.0.1', '[::1]'].includes(location.hostname);
const time = new Intl.DateTimeFormat(document.documentElement.lang, { timeStyle: 'medium' });
deviceTest.hidden = !local;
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

let lastEvents;
let connected = false;
let sending = false;

function renderControls() {
  send.disabled = !connected || sending;
  deviceTest.disabled = !local || !connected || sending;
}

function loadSample(name, sample) {
  eventName.value = name;
  payload.value = JSON.stringify(sample, null, 2);
  sendStatus.textContent = '';
  payload.focus();
}

document.querySelector('#mqtt-dummy-order').addEventListener('click', () =>
  loadSample('dummy-order', { orderId: 900001, fishId: [4, 4, 8] }));
document.querySelector('#mqtt-dummy-status').addEventListener('click', () =>
  loadSample('dummy-status', { orderId: 900001, status: 'processing' }));

async function publish(path, body, status) {
  sending = true;
  renderControls();
  status.textContent = 'Sending…';
  try {
    const response = await fetch(path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      signal: AbortSignal.timeout(6000),
      body: JSON.stringify(body),
    });
    if (response.status === 429) throw new Error('Event limit reached. Try again in a minute.');
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.message ?? `Could not send (HTTP ${response.status}).`);
    status.textContent = `Broker accepted ${data.topic}.`;
  } catch (error) {
    status.textContent = error.message;
  } finally {
    sending = false;
    renderControls();
  }
}

deviceTest.addEventListener('click', () => {
  if (!deviceTest.disabled) publish('/api/warehouse/mqtt/test-order', {}, deviceTestStatus);
});

form.addEventListener('submit', async event => {
  event.preventDefault();
  if (send.disabled) return;

  try { JSON.parse(payload.value); }
  catch {
    sendStatus.textContent = 'Enter valid JSON.';
    payload.focus();
    return;
  }

  await publish('/api/warehouse/mqtt/events', { name: eventName.value, payload: payload.value }, sendStatus);
});

function showConnection(label, connected) {
  if (connection.textContent !== label) connection.textContent = label;
  connection.toggleAttribute('data-high', connected);
}

function render(snapshot) {
  connected = snapshot.connection === 'connected';
  showConnection(connectionLabels[snapshot.connection] ?? 'Monitor unavailable', connected);
  renderControls();
  empty.textContent = snapshot.connection === 'connected'
    ? 'Listening for warehouse events.'
    : 'Warehouse events will appear when the broker connects.';

  const eventsKey = JSON.stringify(snapshot.events);
  if (eventsKey === lastEvents) return;
  lastEvents = eventsKey;
  const eventRows = snapshot.events.map(event => {
    const row = document.createElement('tr');
    const label = event.topic ?? eventLabels[event.status];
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
    empty.textContent = 'The website could not load warehouse events.';
  }
  setTimeout(refresh, 3000);
}

refresh();
