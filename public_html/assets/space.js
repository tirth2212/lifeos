// Which space this tab works in: "mine" (yours alone) or "ours" (your household's shared space).
// Load before storage.js. The choice belongs to this tab (sessionStorage), so two tabs can sit in different spaces.
// In Ours the browser adds X-Space: ours to requests for the shared routes only. The server checks household
// membership on every request and refuses every other route in Ours, so this list only decides which requests ask.
(() => {
  const KEY = 'lifeos_space';
  const SHARED = ['/state.php', '/kanban.php', '/attachments.php', '/finance-obligations.php', '/habittify/api.php'];
  let space = 'mine';
  try { if (sessionStorage.getItem(KEY) === 'ours') space = 'ours'; } catch { /* Storage may be unavailable. */ }
  document.documentElement.dataset.space = space;

  function choose(next) {
    try { sessionStorage.setItem(KEY, next); } catch { return; }
    window.top.location.reload();
  }
  window.lifeOsSpace = Object.freeze({
    current: () => space,
    set(next) { if ((next === 'mine' || next === 'ours') && next !== space) choose(next); },
    // For a tab left in Ours after the household went away: fall back to your own space.
    reset() { if (space === 'ours') choose('mine'); },
  });
  if (space !== 'ours') return;

  const shared = target => {
    try {
      const url = new URL(target, location.href);
      return url.origin === location.origin && SHARED.includes(url.pathname);
    } catch { return false; }
  };

  const nativeFetch = window.fetch;
  window.fetch = function (input, init) {
    const target = typeof input === 'string' ? input : input && input.url !== undefined ? input.url : String(input);
    if (!shared(target)) return nativeFetch.call(this, input, init);
    const headers = new Headers(init?.headers ?? (input && typeof input === 'object' ? input.headers : undefined));
    headers.set('X-Space', 'ours');
    return nativeFetch.call(this, input, { ...init, headers });
  };

  // Attachment uploads use XMLHttpRequest for progress, which fetch does not report.
  const open = XMLHttpRequest.prototype.open;
  const send = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (method, url, ...rest) {
    this.lifeOsShared = shared(String(url));
    return open.call(this, method, url, ...rest);
  };
  XMLHttpRequest.prototype.send = function (body) {
    if (this.lifeOsShared) this.setRequestHeader('X-Space', 'ours');
    return send.call(this, body);
  };

  // A plain download link cannot carry a header, so fetch the file and save it.
  const failed = () => {
    const text = window.lifeOsI18n?.t('Could not download the file. Try again.') ?? 'Could not download the file. Try again.';
    if (typeof alert === 'function') alert(text);
  };
  document.addEventListener('click', event => {
    const link = event.target?.closest?.('a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) return undefined;
    if (!link.hasAttribute('download') || !shared(link.href)) return undefined;
    event.preventDefault();
    const name = link.getAttribute('download') || 'download';
    return nativeFetch.call(window, link.href, { headers: { 'X-Space': 'ours' }, credentials: 'same-origin', redirect: 'error' })
      .then(response => {
        if (!response.ok) throw new Error('Download failed');
        return response.blob();
      })
      .then(blob => {
        const url = URL.createObjectURL(blob);
        const saved = document.createElement('a');
        saved.href = url;
        saved.download = name;
        document.body.append(saved);
        saved.click();
        saved.remove();
        setTimeout(() => URL.revokeObjectURL(url), 60000);
      })
      .catch(failed);
  });
})();
