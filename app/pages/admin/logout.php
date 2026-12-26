<?php
declare(strict_types=1);
require_once __DIR__ . '/../../bootstrap.php';

logout_user();
start_fresh_session();
flash('success', 'Admin session closed.');
redirect('login.php');
