const connection = document.querySelector('#mqtt-connection');
const empty = document.querySelector('#mqtt-empty');
const table = document.querySelector('#mqtt-table');
const rows = document.querySelector('#mqtt-events');
const form = document.querySelector('#mqtt-event-form');
const eventName = document.querySelector('#mqtt-event-name');
const payload = document.querySelector('#mqtt-event-payload');
const send = document.querySelector('#mqtt-send-event');
const sendStatus = document.querySelector('#mqtt-event-status');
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

let lastEvents;
let connected = false;
let sending = false;

function renderControls() {
  send.disabled = !connected || sending;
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

  sending = true;
  renderControls();
  sendStatus.textContent = 'Sending event…';
  try {
    const response = await fetch('/api/warehouse/mqtt/events', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      signal: AbortSignal.timeout(6000),
      body: JSON.stringify({ name: eventName.value, payload: payload.value }),
    });
    if (response.status === 429) throw new Error('Event limit reached. Try again in a minute.');
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.message ?? `Could not send the event (HTTP ${response.status}).`);
    sendStatus.textContent = `Broker accepted ${data.topic}.`;
  } catch (error) {
    sendStatus.textContent = error.message;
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
