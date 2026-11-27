<?php
session_start();
session_destroy();
// Serve a tiny page (not a redirect) so the cache-wipe script below is
// guaranteed to run. A redirect to index.php?logged_out=1 did not work:
// the site rewrites index.php to the clean URL /index and drops the query
// string, so the wipe script on index.php never ran. This page wipes the
// offline cache + service worker, then goes to the login page. The service
// worker never caches logout.php itself (it is in its skip list), so this
// page always comes fresh from the server.
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Logging out…</title>
<script>
function go(){ window.location.replace('index.php'); }
var jobs = [];
if ('serviceWorker' in navigator) {
    jobs.push(navigator.serviceWorker.getRegistrations().then(function (regs) {
        return Promise.all(regs.map(function (r) { return r.unregister(); }));
    }));
}
if ('caches' in window) {
    jobs.push(caches.keys().then(function (names) {
        return Promise.all(names.map(function (n) { return caches.delete(n); }));
    }));
}
Promise.all(jobs).then(go).catch(go);
setTimeout(go, 2000);
</script>
</head><body>Logging out… <noscript><a href="index.php">Go to login</a></noscript></body></html>