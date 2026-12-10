/* Keeps the Animeoid relay worker running from this admin page on hosts that block background workers. */
(function () {
	var cfg = window.animeoidRelayWorker || {};
	if (!cfg.url || !cfg.nonce) { return; }
	var busy = false;
	function tick() {
		if (busy) { setTimeout(tick, 500); return; }
		busy = true;
		var fd = new FormData();
		fd.append('action', 'animeoid_relay_browser_worker');
		fd.append('nonce', cfg.nonce);
		fetch(cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {}).then(function () { busy = false; setTimeout(tick, 1000); });
	}
	tick();
})();
