<?php
// ------------------------------
// 1. include tiny framework
// ------------------------------
$tiny_path = isset($_SERVER['TINY_PATH']) ? tiny::trim($_SERVER['TINY_PATH']) : implode('/', explode('/', __DIR__, -1)) . '/tiny';
require_once $tiny_path . '/tiny.php';

// ------------------------------
// 2. list your jobs
// ------------------------------
// Test job
// tiny::scheduler()->job('Test/job')->everySecond(10);

// Remove sessions whose expiry has passed. Off the hour so it does not land
// with everything else that runs at midnight.
tiny::scheduler()->job('Sessions/prune')->daily(3, 17);

// Settlements, Credits and Replenish were registered here but no such job
// classes exist in this repo -- they came in with the framework scaffolding
// from another application, and the scheduler has been failing to find them
// every minute since. Removed rather than commented out; git has them if they
// are ever wanted.

// ------------------------------
// 3. run the scheduler
// ------------------------------
tiny::scheduler()->run();
// ------------------------------
