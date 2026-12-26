<?php
declare(strict_types=1);

/**
 * account.mbca.com.np/ — sends each person to their own start page.
 *
 * The firm's public home page is the website (mbca.com.np, the mbca-website
 * repo). This address only signs people in and sends them on:
 *
 *   Not signed in  → the login page
 *   Signed in      → their start page (role_home_path(): the platform for
 *                    admins, the staff dashboard, a company's own books, or a
 *                    work client's dashboard on the work portal)
 */
require_once __DIR__ . '/../app/bootstrap.php';

redirect(current_user() ? role_home_path() : 'login.php');
