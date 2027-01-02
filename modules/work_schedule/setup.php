<?php
// Moved to the Work Schedule app; old links land there through the launcher hand-off.
$q = $_SERVER['QUERY_STRING'] ?? '';
header('Location: index.php?to=' . rawurlencode('setup.php' . ($q !== '' ? '?' . $q : '')));
exit;
