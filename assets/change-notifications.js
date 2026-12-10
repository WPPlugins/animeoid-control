/* Authenticated dashboard polling. No closed-browser push claim or external service. */
(() => {
 const config = window.AnimeoidChanges;
 if (!config) return;
 const key = 'animeoid-change-cursor:' + config.site;
 let cursor = 0; try { cursor = Number(localStorage.getItem(key) || 0); } catch (_) {}
 let initialized = cursor > 0, busy = false;
 const button = document.getElementById('animeoid-alert-permission');
 const status = document.getElementById('animeoid-alert-status');
 if (button) button.addEventListener('click', async () => {
  if (!('Notification' in window)) { if (status) status.textContent = 'This browser does not support notifications.'; return; }
  const permission = await Notification.requestPermission();
  if (status) status.textContent = permission === 'granted' ? 'Enabled while the dashboard is open.' : 'Browser alerts are not enabled.';
 });
 async function poll() {
  if (busy) return; busy = true;
  try {
   const response = await fetch(config.url + '?after_id=' + cursor, {headers: {'X-WP-Nonce': config.nonce}, credentials: 'same-origin'});
   if (!response.ok) { if (status && [401,403].includes(response.status)) status.textContent = 'Refresh the dashboard to restore authenticated alerts.'; return; }
   const data = await response.json();
   if (initialized && 'Notification' in window && Notification.permission === 'granted') {
    for (const item of data.items) {
     const link = new URL(item.url, location.href);
     if (link.origin !== location.origin) continue;
     const notification = new Notification('Animeoid changed your website', {body: item.message, tag: 'animeoid-' + item.id});
     notification.onclick = () => { window.open(link.href, '_blank', 'noopener'); notification.close(); };
    }
   }
   cursor = Math.max(cursor, Number((initialized ? data.next_after_id : data.latest_id) || cursor)); try { localStorage.setItem(key, cursor); } catch (_) {}
   initialized = true;
  } catch (_) { /* A transient read failure never repeats a write. */ }
  finally { busy = false; }
 }
 poll(); setInterval(poll, 15000);
})();
