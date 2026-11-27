<?php
session_start();
session_destroy();
// logged_out=1 tells index.php to unregister the service worker and wipe
// the offline cache, so the logged-in pages cannot come back from cache
// after logout (that is what made logout look broken).
header("Location: index.php?logged_out=1");
exit();
?>