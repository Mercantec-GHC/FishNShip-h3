const maxLines = 600;
const taggedLine = /^\[(\d+) ms\]\s+\[([A-Z][A-Z0-9_-]*)\]\s*(.*)$/;
const problem = /\b(rejected|failed|error|unmapped)\b/i;
const mqttTags = new Set(['HEARTBEAT', 'MQTT', 'ORDER', 'JSON', 'MOTOR', 'COMMAND']);

function formattedUptime(value) {
  const ms = Number(value);
  const hours = String(Math.floor(ms / 3600000)).padStart(2, '0');
  const minutes = String(Math.floor(ms / 60000) % 60).padStart(2, '0');
  const seconds = String(Math.floor(ms / 1000) % 60).padStart(2, '0');
  const fraction = String(ms % 1000).padStart(3, '0');
  return `${hours}:${minutes}:${seconds}.${fraction}`;
}

function createRow(raw, match) {
  const row = document.createElement('div');
  row.className = 'serial-line';
  const [, uptime, tag, message] = match ?? [];
  row.dataset.kind = problem.test(raw) ? 'problem' : (tag ?? 'raw').toLowerCase();
  for (const [className, value] of [
    ['serial-time', uptime ? formattedUptime(uptime) : ''],
    ['serial-tag', tag ?? ''],
    ['serial-message', message ?? raw],
  ]) {
    const part = document.createElement('span');
    part.className = className;
    part.textContent = value;
    row.append(part);
  }
  return row;
}

export function createSerialConsole() {
  const panel = document.querySelector('#serial');
  const dialog = document.querySelector('#serial-dialog');
  const log = document.querySelector('#serial-log');
  const empty = log.querySelector('.serial-empty');
  const count = document.querySelector('#serial-count');
  const expand = document.querySelector('#expand-serial');
  const clear = document.querySelector('#clear-serial');
  const copy = document.querySelector('#copy-serial');
  const showAll = document.querySelector('#serial-show-all');
  const follow = document.querySelector('#serial-follow');
  const lines = [];
  let copyTimer;

  function isVisible(line) {
    return showAll.checked || mqttTags.has(line.tag);
  }

  function scrollToLatest() {
    if (follow.checked) log.scrollTop = log.scrollHeight;
  }

  function updateSummary() {
    const shown = log.childElementCount - 1;
    const hidden = lines.length - shown;
    count.textContent = hidden ? `${shown} visible · ${hidden} hidden` : `${shown} ${shown === 1 ? 'line' : 'lines'}`;
    empty.hidden = shown > 0;
    empty.textContent = hidden ? 'All received lines are hidden by the current filter.' : 'Waiting for serial output…';
    copy.disabled = shown === 0;
    clear.disabled = lines.length === 0;
    scrollToLatest();
  }

  function append(batch) {
    const added = document.createDocumentFragment();
    for (const input of batch) {
      const raw = input.trimEnd().slice(0, 2048);
      if (!raw) continue;
      const match = taggedLine.exec(raw);
      const line = { raw, tag: match?.[2], row: createRow(raw, match) };
      lines.push(line);
      if (isVisible(line)) added.append(line.row);
    }

    if (lines.length > maxLines) {
      for (const line of lines.splice(0, lines.length - maxLines)) line.row.remove();
    }
    log.append(added);
    updateSummary();
  }

  showAll.addEventListener('change', () => {
    log.replaceChildren(empty, ...lines.filter(isVisible).map(line => line.row));
    updateSummary();
  });
  follow.addEventListener('change', scrollToLatest);
  clear.addEventListener('click', () => {
    lines.length = 0;
    log.replaceChildren(empty);
    updateSummary();
  });
  copy.addEventListener('click', async () => {
    clearTimeout(copyTimer);
    try {
      await navigator.clipboard.writeText(lines.filter(isVisible).map(line => line.raw).join('\n'));
      copy.textContent = 'Copied';
    } catch {
      copy.textContent = 'Copy failed';
    }
    copyTimer = setTimeout(() => { copy.textContent = 'Copy visible'; }, 1800);
  });

  expand.addEventListener('click', () => {
    if (dialog.open) {
      dialog.close();
      return;
    }
    const position = log.scrollTop;
    dialog.append(panel);
    dialog.showModal();
    expand.textContent = 'Close expanded monitor';
    expand.focus();
    log.scrollTop = position;
    scrollToLatest();
  });
  dialog.addEventListener('close', () => {
    const position = log.scrollTop;
    dialog.before(panel);
    expand.textContent = 'Expand';
    expand.focus({ preventScroll: true });
    log.scrollTop = position;
    scrollToLatest();
  });

  return { append };
}
