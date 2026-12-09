const connection = document.querySelector('#mqtt-connection');
const controller = document.querySelector('#mqtt-controller');
const empty = document.querySelector('#mqtt-empty');
const table = document.querySelector('#mqtt-table');
const rows = document.querySelector('#mqtt-events');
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

function showConnection(label, connected) {
  if (connection.textContent !== label) connection.textContent = label;
  connection.toggleAttribute('data-high', connected);
}

function render(snapshot) {
  showConnection(connectionLabels[snapshot.connection] ?? 'Monitor unavailable', snapshot.connection === 'connected');
  controller.textContent = eventLabels[snapshot.controller?.status] ?? 'Controller status unknown';
  empty.textContent = snapshot.connection === 'connected'
    ? 'Listening for warehouse events.'
    : 'Warehouse events will appear when the broker connects.';

  const eventsKey = JSON.stringify(snapshot.events);
  if (eventsKey === lastEvents) return;
  lastEvents = eventsKey;
  const eventRows = snapshot.events.map(event => {
    const row = document.createElement('tr');
    const label = eventLabels[event.status];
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
    showConnection('Monitor unavailable', false);
    controller.textContent = 'Controller status unknown';
    empty.textContent = 'The website could not load warehouse events.';
  }
  setTimeout(refresh, 3000);
}

refresh();
