<?php
/** @var string $mode @var string $csrf @var string $version */
?><!doctype html>
<html lang="<?= h(I18n::current()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h($csrf) ?>">
<meta name="app-version" content="<?= h($version) ?>">
<title><?= h($mode === 'setup' ? t('Installera') : t('Logga in')) ?> · InfluxDB Data Manager</title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<script src="assets/theme.js"></script>
<link href="assets/vendor/bootstrap.min.css" rel="stylesheet">
<link href="assets/app.css" rel="stylesheet">
</head>
<body class="auth-page">
<main class="auth-shell">
 <div class="d-flex justify-content-end mb-2"><?= locale_switch_links() ?></div>
 <div class="card auth-card shadow-lg">
  <div class="card-body p-4 p-md-5">
   <div class="d-flex align-items-center gap-2 mb-4">
    <span class="brand-mark" aria-hidden="true">IDM</span>
    <div>
     <h1 class="h4 mb-0">InfluxDB <span class="text-primary">Data Manager</span></h1>
     <div class="small text-body-secondary">Säker administration av InfluxDB 2.x</div>
    </div>
   </div>
   <div id="authAlert" class="alert alert-danger d-none" role="alert"></div>
   <?php if ($mode === 'setup'): ?>
    <h2 class="h5">Skapa administratörskonto</h2>
    <p class="text-body-secondary">Databasen är tom. Skapa det första kontot – det får fullständig administratörsbehörighet. Lösenordet måste vara minst 10 tecken.</p>
   <?php else: ?>
    <h2 class="h5">Logga in</h2>
    <p class="text-body-secondary">Ange dina kontouppgifter för att fortsätta.</p>
   <?php endif; ?>
   <form id="authForm" data-mode="<?= h($mode) ?>" autocomplete="on">
    <div class="mb-3">
     <label class="form-label" for="authUsername">Användarnamn</label>
     <input class="form-control" id="authUsername" name="username" autocomplete="username" required minlength="3" maxlength="64" autofocus>
    </div>
    <div class="mb-3">
     <label class="form-label" for="authPassword">Lösenord</label>
     <input class="form-control" id="authPassword" name="password" type="password" autocomplete="<?= $mode === 'setup' ? 'new-password' : 'current-password' ?>" required minlength="10" maxlength="200">
    </div>
    <?php if ($mode === 'setup'): ?>
    <div class="mb-4">
     <label class="form-label" for="authPasswordConfirm">Upprepa lösenord</label>
     <input class="form-control" id="authPasswordConfirm" type="password" autocomplete="new-password" required minlength="10" maxlength="200">
    </div>
    <?php endif; ?>
    <button class="btn btn-primary w-100" id="authSubmit" type="submit"><?= $mode === 'setup' ? 'Skapa konto och logga in' : 'Logga in' ?></button>
   </form>
   <p class="small text-body-secondary mt-4 mb-0">Applikationen har ingen självregistrering. Konton skapas av en administratör.</p>
  </div>
 </div>
 <div class="text-center small text-body-secondary mt-3">InfluxDB Data Manager <?= h($version) ?></div>
</main>
<script src="assets/auth.js"></script>
</body>
</html>
