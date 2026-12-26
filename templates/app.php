<?php
/** @var array<string,mixed> $user @var string $csrf @var string $version @var bool $canEdit @var bool $isAdmin */
?><!doctype html>
<html lang="<?= h(I18n::current()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h($csrf) ?>">
<meta name="app-version" content="<?= h($version) ?>">
<title>InfluxDB Data Manager</title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<script src="assets/theme.js"></script>
<link href="assets/vendor/bootstrap.min.css" rel="stylesheet">
<link href="assets/vendor/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="assets/app.css" rel="stylesheet">
</head>
<body data-user-id="<?= (int)$user['id'] ?>" data-role="<?= h($user['role']) ?>" data-username="<?= h($user['username']) ?>" data-can-edit="<?= $canEdit ? '1' : '0' ?>" data-is-admin="<?= $isAdmin ? '1' : '0' ?>">
<nav class="navbar navbar-expand-lg bg-body-tertiary border-bottom sticky-top">
 <div class="container-fluid">
  <a class="navbar-brand mb-0 h1" href="#">InfluxDB <span class="text-primary">Data Manager</span></a>
  <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="Meny">
   <span class="navbar-toggler-icon"></span>
  </button>
  <div class="collapse navbar-collapse" id="mainNav">
   <div class="d-flex flex-wrap gap-2 align-items-center ms-lg-auto mt-2 mt-lg-0">
    <div class="nav-field">
     <label class="visually-hidden" for="connectionSelect">Aktiv anslutning</label>
     <select id="connectionSelect" class="form-select form-select-sm connection-select" aria-label="Aktiv anslutning"></select>
    </div>
    <div class="nav-field">
     <label class="visually-hidden" for="orgSelect">Organisation</label>
     <select id="orgSelect" class="form-select form-select-sm org-select" aria-label="Organisation"></select>
    </div>
    <?= locale_switch_links() ?>
    <button id="themeToggle" class="btn btn-sm btn-outline-secondary" type="button" aria-label="Växla ljust och mörkt tema">Växla tema</button>
    <span class="badge text-bg-secondary" id="userBadge"><?= h($user['username']) ?> · <?= h($user['role']) ?></span>
    <button id="logoutBtn" class="btn btn-sm btn-outline-danger" type="button">Logga ut</button>
   </div>
  </div>
 </div>
</nav>

<main class="container-fluid py-3 py-lg-4">
 <div id="noConnection" class="alert alert-warning d-none" role="alert">
  <strong>Ingen InfluxDB-anslutning är konfigurerad.</strong>
  <span id="noConnectionText"></span>
 </div>

 <ul class="nav nav-pills app-tabs mb-3" id="mainTabs" role="tablist">
  <li class="nav-item"><button class="nav-link active" type="button" data-section="explore">Utforska</button></li>
  <li class="nav-item"><button class="nav-link" type="button" data-section="import">Importera</button></li>
  <?php if ($isAdmin): ?>
  <li class="nav-item"><button class="nav-link" type="button" data-section="migration">Migrering</button></li>
  <li class="nav-item"><button class="nav-link" type="button" data-section="connections">Anslutningar</button></li>
  <li class="nav-item"><button class="nav-link" type="button" data-section="users">Användare</button></li>
  <li class="nav-item"><button class="nav-link" type="button" data-section="backup">Backup</button></li>
  <li class="nav-item"><button class="nav-link" type="button" data-section="audit">Aktivitet</button></li>
  <?php endif; ?>
  <li class="nav-item"><button class="nav-link" type="button" data-section="account">Konto</button></li>
 </ul>

 <section class="app-section" id="section-explore">
  <div id="exploreBody">
   <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold">Filtrera data</div>
    <div class="card-body">
     <div class="row g-2 align-items-end">
      <div class="col-6 col-lg-3 col-xxl-2">
       <label class="form-label small" for="bucketSelect">Bucket</label>
       <select id="bucketSelect" class="form-select"></select>
      </div>
      <div class="col-6 col-lg-3 col-xxl-2">
       <label class="form-label small" for="measurementSelect">Measurement</label>
       <select id="measurementSelect" class="form-select"></select>
      </div>
      <div class="col-6 col-lg-3 col-xxl-2">
       <label class="form-label small" for="fieldSelect">Field</label>
       <select id="fieldSelect" class="form-select"><option value="">Alla fields</option></select>
      </div>
      <div class="col-6 col-lg-3 col-xxl-2">
       <label class="form-label small" for="valueFilter">Specifikt värde</label>
       <input id="valueFilter" class="form-control" type="text" maxlength="500" placeholder="Valfritt exakt värde">
      </div>
      <div class="col-6 col-lg-3 col-xxl-1">
       <label class="form-label small" for="lookbackSelect">Metadata</label>
       <select id="lookbackSelect" class="form-select">
        <option value="-1d">24 h</option><option value="-7d">7 d</option>
        <option value="-30d" selected>30 d</option><option value="-90d">90 d</option>
        <option value="-365d">1 år</option>
       </select>
      </div>
      <div class="col-6 col-lg-3 col-xxl-1">
       <label class="form-label small" for="limitSelect">Max rader</label>
       <select id="limitSelect" class="form-select">
        <option>100</option><option selected>500</option><option>1000</option><option>2500</option><option>5000</option>
       </select>
      </div>
      <div class="col-6 col-lg-3">
       <label class="form-label small" for="startTime">Från</label>
       <input id="startTime" class="form-control" type="datetime-local" step="1">
      </div>
      <div class="col-6 col-lg-3">
       <label class="form-label small" for="stopTime">Till</label>
       <input id="stopTime" class="form-control" type="datetime-local" step="1">
      </div>
     </div>
     <div class="row g-2 align-items-end mt-1">
      <div class="col-12 col-lg-9">
       <label class="form-label small d-block">Tag-filter <span class="text-body-secondary fw-normal">(nyckel = värde)</span></label>
       <div id="tagFilters" class="d-flex flex-column gap-2"></div>
       <datalist id="tagKeyList"></datalist>
       <button id="addTagFilter" class="btn btn-sm btn-outline-secondary mt-2" type="button">+ Lägg till tag-filter</button>
      </div>
      <div class="col-12 col-lg-3">
       <div class="d-flex flex-wrap gap-2 justify-content-lg-end">
        <button id="resetFiltersBtn" class="btn btn-outline-secondary" type="button">Återställ</button>
        <button id="loadDataBtn" class="btn btn-primary" type="button">Hämta data</button>
       </div>
      </div>
     </div>
     <div class="form-text mt-2">Tidsintervallet är obligatoriskt och begränsat. Data läses aldrig obegränsat – högst valt antal rader returneras. Standard är senaste 24 timmarna.</div>
    </div>
   </div>

   <div class="d-flex flex-wrap gap-2 justify-content-end mb-3">
    <button id="exportCsvBtn" class="btn btn-outline-success btn-sm" type="button">Exportera CSV</button>
    <button id="exportJsonBtn" class="btn btn-outline-success btn-sm" type="button">Exportera JSON</button>
    <?php if ($isAdmin): ?><button id="openMigrationBtn" class="btn btn-outline-warning btn-sm" type="button">Bygg om measurement…</button><?php endif; ?>
    <?php if ($isAdmin): ?><button id="openDeleteMeasurementBtn" class="btn btn-outline-danger btn-sm" type="button">Ta bort measurement…</button><?php endif; ?>
   </div>

   <div class="card shadow-sm mb-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
     <span class="fw-semibold">Diagram</span>
     <div class="d-flex flex-wrap gap-3 align-items-center">
      <div class="d-flex align-items-center gap-2">
       <label class="small mb-0" for="chartResolution">Upplösning</label>
       <select id="chartResolution" class="form-select form-select-sm">
        <option value="auto">Auto</option><option value="60">1 min</option><option value="300">5 min</option>
        <option value="900">15 min</option><option value="3600">1 tim</option><option value="21600">6 tim</option><option value="86400">1 dag</option>
       </select>
      </div>
      <div class="form-check form-switch mb-0">
       <input class="form-check-input" type="checkbox" id="chartNormalize">
       <label class="form-check-label small" for="chartNormalize">Normalisera (jämför former)</label>
      </div>
     </div>
    </div>
    <div class="card-body">
     <div id="chartEmpty" class="text-body-secondary small">Hämta numeriska data för att se tidsserier. Flera fields och taggkombinationer ritas som separata serier.</div>
     <div id="chartWrap" class="chart-wrap d-none"><canvas id="chartCanvas" aria-label="Tidsseriediagram" role="img"></canvas></div>
     <div id="chartNote" class="small text-body-secondary mt-2"></div>
    </div>
   </div>

   <div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
     <div class="fw-semibold">Datapunkter <span id="resultSummary" class="text-body-secondary small fw-normal"></span></div>
     <?php if ($canEdit): ?>
     <div id="bulkToolbar" class="d-flex flex-wrap gap-2 align-items-center">
      <span id="selectedCount" class="badge text-bg-secondary">0 valda</span>
      <button id="bulkEditBtn" class="btn btn-sm btn-outline-primary" type="button" disabled>Redigera värden</button>
      <button id="bulkTimeBtn" class="btn btn-sm btn-outline-primary" type="button" disabled>Ändra tid</button>
      <button id="bulkMeasurementBtn" class="btn btn-sm btn-outline-primary" type="button" disabled>Byt measurement</button>
      <button id="bulkCopyBtn" class="btn btn-sm btn-outline-primary" type="button" disabled>Kopiera</button>
      <button id="bulkDeleteBtn" class="btn btn-sm btn-outline-danger" type="button" disabled>Radera</button>
     </div>
     <?php endif; ?>
    </div>
    <div class="table-responsive">
     <table id="dataTable" class="table table-sm table-hover align-middle w-100">
      <caption class="visually-hidden">Datapunkter från vald bucket, measurement och tidsintervall</caption>
      <thead>
       <tr>
        <?php if ($canEdit): ?><th class="select-col"><input class="form-check-input" type="checkbox" id="selectAllRows" aria-label="Välj alla rader"></th><?php endif; ?>
        <th>Tid</th><th>Field</th><th>Värde</th><th>Typ</th><th>Taggar</th>
        <?php if ($canEdit): ?><th>Åtgärder</th><?php endif; ?>
       </tr>
      </thead>
      <tbody></tbody>
     </table>
    </div>
    <div class="card-footer small text-body-secondary">
     En InfluxDB-punkt identifieras av measurement + taggar + tidpunkt. Ett field-värde kan ändras för sig, men radering tar bort hela punkten (alla fields).
    </div>
   </div>
  </div>
 </section>

 <?php if ($isAdmin): ?>
 <section class="app-section d-none" id="section-migration">
  <div class="alert alert-warning small">
   <strong>Viktigt – stoppa datainsamlingen innan du börjar.</strong> En staging-measurement skapas i samma bucket med samma taggar, tidsstämplar och alla fields.
   Ett valt field konverteras till en ny datatyp. Käll-measurementen ändras inte förrän du uttryckligen tar bort den efter verifiering.
   Stäng av datainsamling och andra skrivare mot källan under tiden; annars kan den gamla measurementen återskapas eller valideringen misslyckas. Kräver administratörsroll.
  </div>
  <div class="row g-3">
   <div class="col-xl-4">
    <div class="card shadow-sm">
     <div class="card-header fw-semibold">Ny staging-ombyggnad</div>
     <div class="card-body">
      <div class="row g-2 mb-2">
       <div class="col-6">
        <label class="form-label" for="rebuildBucketSelect">Bucket</label>
        <select id="rebuildBucketSelect" class="form-select form-select-sm"></select>
       </div>
       <div class="col-6">
        <label class="form-label" for="rebuildMeasurementSelect">Measurement</label>
        <select id="rebuildMeasurementSelect" class="form-select form-select-sm"></select>
       </div>
      </div>
      <div class="form-text mb-2">Anslutning och organisation väljs i sidhuvudet. Aktiv källa: <strong id="rebuildSourceLabel">–</strong></div>
      <button id="rebuildDeleteMeasurementBtn" class="btn btn-sm btn-outline-danger w-100 mb-2" type="button">Ta bort measurement…</button>
      <div class="mb-2">
       <label class="form-label" for="rebuildStaging">Staging-measurement</label>
       <input id="rebuildStaging" class="form-control" maxlength="255" autocomplete="off">
       <div class="form-text">Nytt namn i samma bucket. Måste vara tomt på data.</div>
      </div>
      <div class="mb-2">
       <div class="form-label">Field-konverteringar <span class="text-body-secondary fw-normal">(valfritt)</span></div>
       <div id="rebuildConversions" class="vstack gap-2"></div>
       <button id="rebuildAddConversionBtn" class="btn btn-sm btn-outline-secondary mt-2" type="button">+ Lägg till field-konvertering</button>
       <datalist id="rebuildFieldList"></datalist>
       <div class="form-text">Ett field per rad. Lämna listan tom för att kopiera alla fields oförändrade – till exempel för att återanvända ett measurementnamn.</div>
      </div>
      <div class="mb-3">
       <label class="form-label" for="rebuildWindow">Tidsfönster per steg</label>
       <select id="rebuildWindow" class="form-select">
        <option value="86400">1 dag</option><option value="604800" selected>7 dagar</option><option value="2592000">30 dagar</option>
       </select>
       <div class="form-text">Mindre fönster ger kortare steg. Alla tider för mätningen täcks av jobbet.</div>
      </div>
      <div class="form-check mb-2">
       <input class="form-check-input" type="checkbox" id="rebuildSourceStopped">
       <label class="form-check-label small" for="rebuildSourceStopped">Jag har stoppat datainsamlingen mot den här measurementen tills ombyggnaden är klar.</label>
      </div>
      <button id="rebuildStartBtn" class="btn btn-warning w-100" type="button" disabled>Starta staging-ombyggnad</button>
      <div class="form-text mt-2">Alla fields kopieras. Värden som inte kan konverteras stoppar jobbet och rapporteras. Inget skrivs över förrän du aktiverar den verifierade staging-measurementen.</div>
     </div>
    </div>
   </div>
   <div class="col-xl-8">
    <div class="card shadow-sm mb-3">
     <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span class="fw-semibold">Aktuellt rebuild-jobb</span>
      <span id="rebuildJobStatusBadge" class="badge text-bg-secondary d-none"></span>
     </div>
     <div class="card-body">
      <div id="rebuildNoJob" class="text-body-secondary small">Inget jobb valt. Starta en ny ombyggnad eller välj ett jobb i listan.</div>
      <div id="rebuildJobDetail" class="d-none">
       <h3 id="rebuildJobTitle" class="h6 mb-2"></h3>
       <div class="progress" role="progressbar" aria-label="Rebuild-förlopp" aria-valuemin="0" aria-valuemax="100">
        <div id="rebuildProgressBar" class="progress-bar" style="width:0%"></div>
       </div>
       <div id="rebuildProgressText" class="small text-body-secondary mt-1"></div>
       <div id="rebuildJobMeta" class="small mt-3"></div>
       <div id="rebuildJobError" class="alert alert-danger small d-none mt-3"></div>
       <div id="rebuildJobCounts" class="small mt-3"></div>
       <div id="rebuildJobActions" class="d-flex flex-wrap gap-2 mt-3">
        <button id="rebuildResumeBtn" class="btn btn-sm btn-primary d-none" type="button">Fortsätt jobbet</button>
        <button id="rebuildStopBtn" class="btn btn-sm btn-outline-danger d-none" type="button">Stoppa och ta bort staging</button>
        <button id="rebuildActivateBtn" class="btn btn-sm btn-success d-none" type="button">Använd staging</button>
        <button id="rebuildDeleteStagingBtn" class="btn btn-sm btn-outline-danger d-none" type="button">Ta bort staging</button>
        <button id="rebuildDeleteSourceBtn" class="btn btn-sm btn-danger d-none" type="button">Ta bort gamla measurementen…</button>
       </div>
       <div id="rebuildJobHint" class="small text-body-secondary mt-3"></div>
      </div>
     </div>
    </div>
    <div class="card shadow-sm">
     <div class="card-header d-flex justify-content-between align-items-center">
      <span class="fw-semibold">Senaste rebuild-jobb</span>
      <button id="rebuildRefreshJobsBtn" class="btn btn-sm btn-outline-secondary" type="button">Uppdatera</button>
     </div>
     <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
       <thead><tr><th>Skapad</th><th>Källa → staging</th><th>Field → typ</th><th>Status</th><th></th></tr></thead>
       <tbody id="rebuildJobsBody"></tbody>
      </table>
     </div>
    </div>
   </div>
  </div>
 </section>
 <?php endif; ?>

 <section class="app-section d-none" id="section-import">
  <div class="card shadow-sm mx-auto section-narrow">
   <div class="card-header fw-semibold">Importera data</div>
   <div class="card-body">
    <p class="text-body-secondary">Importen skriver till bucketen <strong id="importBucketLabel">–</strong> i den aktiva anslutningen. Byt bucket i vyn <em>Utforska</em> om du vill importera någon annanstans.</p>
    <?php if (!$canEdit): ?><div class="alert alert-info">Din roll är skrivskyddad. Du kan inte importera data.</div><?php endif; ?>
    <div class="row g-3">
     <div class="col-md-4">
      <label class="form-label" for="importFormat">Format</label>
      <select id="importFormat" class="form-select"><option value="csv">CSV</option><option value="json">JSON</option></select>
     </div>
     <div class="col-md-8">
      <label class="form-label" for="importFile">Fil (max 5 MB)</label>
      <input class="form-control" type="file" id="importFile" accept=".csv,.json,text/csv,application/json">
     </div>
     <div class="col-12">
      <label class="form-label" for="importText">…eller klistra in innehållet</label>
      <textarea id="importText" class="form-control font-monospace" rows="8" spellcheck="false" placeholder="time,measurement,field,value,type,tags"></textarea>
     </div>
     <div class="col-12 d-flex justify-content-end">
      <button id="importPreviewBtn" class="btn btn-primary" type="button" <?= $canEdit ? '' : 'disabled' ?>>Förhandsgranska import</button>
     </div>
    </div>
    <details class="mt-4">
     <summary>Formatbeskrivning och exempel</summary>
     <div class="small mt-2">
      <p><strong>CSV</strong> har rubrikkolumnerna <code>time,measurement,field,value,type,tags</code>. <code>type</code> kan utelämnas (gissas då), och <code>tags</code> är ett JSON-objekt. Extra kolumner tolkas som taggar. Tiden ska vara RFC3339 med tidszon, till exempel <code>2026-01-31T12:00:00Z</code>. <code>value</code> skrivs utan citattecken enligt CSV-reglerna.</p>
      <pre class="small">time,measurement,field,value,type,tags
2026-01-31T12:00:00Z,huset,temperatur,21.5,float,"{""rum"":""kök""}"
2026-01-31T12:00:00Z,huset,temperatur,21.7,float,"{""rum"":""kök""}"</pre>
      <p><strong>JSON</strong> kan vara en lista av radobjekt med samma nycklar, eller punktobjekt:</p>
      <pre class="small">[{"time":"2026-01-31T12:00:00Z","measurement":"huset","tags":{"rum":"kök"},
  "fields":{"temperatur":{"value":21.5,"type":"float"}}}]</pre>
      <p class="mb-0">Importera alltid till en testbucket först. InfluxDB:s field-typer är knutna till field och shard; typkonflikter kan neka skrivningen. En import skriver över befintliga field-värden med samma identitet.</p>
     </div>
    </details>
   </div>
  </div>
 </section>

 <?php if ($isAdmin): ?>
 <section class="app-section d-none" id="section-connections">
  <div class="row g-3">
   <div class="col-xl-7">
    <div class="card shadow-sm">
     <div class="card-header fw-semibold">InfluxDB-anslutningar</div>
     <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
       <thead><tr><th>Namn</th><th>URL</th><th>Organisation</th><th>Status</th><th></th></tr></thead>
       <tbody id="connectionsBody"></tbody>
      </table>
     </div>
    </div>
   </div>
   <div class="col-xl-5">
    <div class="card shadow-sm">
     <div class="card-header fw-semibold" id="connectionFormTitle">Ny anslutning</div>
     <div class="card-body">
      <form id="connectionForm" autocomplete="off">
       <input type="hidden" id="connectionId">
       <div class="mb-2"><label class="form-label" for="connName">Namn</label><input id="connName" class="form-control" maxlength="100" required></div>
       <div class="mb-2"><label class="form-label" for="connUrl">InfluxDB URL</label><input id="connUrl" class="form-control" placeholder="http://192.168.1.4:8086" required></div>
       <div class="mb-2"><label class="form-label" for="connOrg">Organisation (namn eller ID)</label><input id="connOrg" class="form-control" required></div>
       <div class="mb-2">
        <label class="form-label" for="connToken">API-token</label>
        <input id="connToken" class="form-control" type="password" autocomplete="new-password">
        <div class="form-text" id="connTokenHint">Token sparas krypterat på servern och visas aldrig igen.</div>
       </div>
       <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit">Spara</button>
        <button class="btn btn-outline-secondary" id="connTestBtn" type="button">Testa anslutning</button>
        <button class="btn btn-outline-secondary d-none" id="connCancelBtn" type="button">Avbryt redigering</button>
       </div>
      </form>
     </div>
    </div>
   </div>
  </div>
 </section>

 <section class="app-section d-none" id="section-users">
  <div class="card shadow-sm">
   <div class="card-header d-flex justify-content-between align-items-center">
    <span class="fw-semibold">Användare</span>
    <button id="newUserBtn" class="btn btn-sm btn-primary" type="button">+ Ny användare</button>
   </div>
   <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
     <thead><tr><th>Användarnamn</th><th>Roll</th><th>Skapad</th><th>Senast inloggad</th><th></th></tr></thead>
     <tbody id="usersBody"></tbody>
    </table>
   </div>
   <div class="card-footer small text-body-secondary">Roller: <strong>viewer</strong> läser och exporterar, <strong>editor</strong> redigerar, importerar och raderar, <strong>admin</strong> hanterar anslutningar, användare och backup.</div>
  </div>
 </section>

 <section class="app-section d-none" id="section-backup">
  <div class="row g-3">
   <div class="col-lg-6">
    <div class="card shadow-sm h-100">
     <div class="card-header fw-semibold">Krypterad konfigurationsbackup</div>
     <div class="card-body">
      <p class="small text-body-secondary">Innehåller användare (lösenordshashar), anslutningar inklusive InfluxDB-token och användarinställningar. Hela innehållet krypteras med din lösenfras (Argon2id + XSalsa20-Poly1305 via libsodium secretbox). Lösenfrasen lagras aldrig.</p>
      <label class="form-label" for="backupPassphrase">Lösenfras (minst 10 tecken)</label>
      <input id="backupPassphrase" class="form-control mb-2" type="password" autocomplete="new-password">
      <div class="d-flex flex-wrap gap-2">
       <button id="backupExportBtn" class="btn btn-primary" type="button">Ladda ner krypterad backup</button>
      </div>
      <hr>
      <h2 class="h6">SQLite-databasbackup</h2>
      <p class="small text-body-secondary mb-2">En konsekvent ögonblicksbild av databasen. Den innehåller krypterade token och lösenordshashar men inga klartexttoken. För att kunna dekryptera token vid återställning krävs samma <code>APP_KEY</code> som nuvarande installation.</p>
      <button id="sqliteBackupBtn" class="btn btn-outline-secondary" type="button">Ladda ner SQLite-backup</button>
     </div>
    </div>
   </div>
   <div class="col-lg-6">
    <div class="card shadow-sm h-100">
     <div class="card-header fw-semibold">Återställ konfiguration</div>
     <div class="card-body">
      <p class="small text-body-secondary">Återställer användare, anslutningar och användarinställningar från en krypterad konfigurationsbackup. Nuvarande användare, anslutningar och sessioner ersätts. Du loggas ut efteråt.</p>
      <div class="mb-2"><label class="form-label" for="restoreFile">Backupfil (.json)</label><input type="file" id="restoreFile" class="form-control" accept=".json,application/json"></div>
      <div class="mb-2"><label class="form-label" for="restorePassphrase">Lösenfras</label><input id="restorePassphrase" class="form-control" type="password" autocomplete="off"></div>
      <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="restoreConfirm"><label class="form-check-label" for="restoreConfirm">Jag förstår att nuvarande användare och anslutningar ersätts.</label></div>
      <button id="restoreBtn" class="btn btn-danger" type="button" disabled>Återställ från backup</button>
     </div>
    </div>
   </div>
  </div>
 </section>

 <section class="app-section d-none" id="section-audit">
  <div class="card shadow-sm">
   <div class="card-header d-flex justify-content-between align-items-center">
    <span class="fw-semibold">Aktivitetslogg <span id="auditTotal" class="text-body-secondary small fw-normal"></span></span>
    <button id="auditRefreshBtn" class="btn btn-sm btn-outline-secondary" type="button">Uppdatera</button>
   </div>
   <div class="table-responsive audit-wrap">
    <table class="table table-sm align-middle mb-0">
     <thead><tr><th>Tid</th><th>Användare</th><th>Åtgärd</th><th>Detaljer</th><th>IP</th></tr></thead>
     <tbody id="auditBody"></tbody>
    </table>
   </div>
  </div>
 </section>
 <?php endif; ?>

 <section class="app-section d-none" id="section-account">
  <div class="row g-3">
   <div class="col-lg-5">
    <div class="card shadow-sm h-100">
     <div class="card-header fw-semibold">Konto</div>
     <div class="card-body">
      <dl class="row mb-0">
       <dt class="col-5">Användarnamn</dt><dd class="col-7" id="accountName"></dd>
       <dt class="col-5">Roll</dt><dd class="col-7" id="accountRole"></dd>
       <dt class="col-5">Version</dt><dd class="col-7"><?= h($version) ?></dd>
      </dl>
     </div>
    </div>
   </div>
   <div class="col-lg-7">
    <div class="card shadow-sm h-100">
     <div class="card-header fw-semibold">Byt lösenord</div>
     <div class="card-body">
      <form id="passwordForm" autocomplete="off">
       <div class="mb-2"><label class="form-label" for="currentPassword">Nuvarande lösenord</label><input id="currentPassword" class="form-control" type="password" autocomplete="current-password" required></div>
       <div class="mb-2"><label class="form-label" for="newPassword">Nytt lösenord (minst 10 tecken)</label><input id="newPassword" class="form-control" type="password" autocomplete="new-password" minlength="10" required></div>
       <div class="mb-3"><label class="form-label" for="confirmPassword">Upprepa nytt lösenord</label><input id="confirmPassword" class="form-control" type="password" autocomplete="new-password" minlength="10" required></div>
       <button class="btn btn-primary" type="submit">Byt lösenord</button>
      </form>
     </div>
    </div>
   </div>
  </div>
 </section>
</main>

<footer class="container-fluid pb-4 small text-body-secondary d-flex justify-content-between">
 <span>InfluxDB Data Manager <?= h($version) ?></span>
 <span>Lokal administrationsapp · skydda med HTTPS bakom reverse proxy</span>
</footer>

<?php if ($canEdit): ?>
<div class="modal fade" id="transformModal" tabindex="-1" aria-labelledby="transformTitle" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <form id="transformForm">
   <div class="modal-header"><h2 class="modal-title fs-5" id="transformTitle">Redigera field-värden</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
   <div class="modal-body">
    <div id="transformSelectionInfo" class="small text-body-secondary mb-3"></div>
    <div class="mb-2"><label class="form-label" for="transformOperation">Åtgärd</label>
     <select id="transformOperation" class="form-select">
      <option value="set">Ange nytt värde</option><option value="multiply">Multiplicera med</option>
      <option value="divide">Dividera med</option><option value="add">Addera</option>
      <option value="subtract">Subtrahera</option><option value="convert">Konvertera datatyp</option>
     </select></div>
    <div class="mb-2" id="transformOperandWrap"><label class="form-label" for="transformOperand" id="transformOperandLabel">Nytt värde</label><input id="transformOperand" class="form-control"></div>
    <div class="mb-2"><label class="form-label" for="transformType">Datatyp efter åtgärd</label><select id="transformType" class="form-select"></select></div>
    <div id="transformNote" class="form-text"></div>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button type="submit" class="btn btn-primary" id="transformSubmitBtn">Förhandsgranska</button></div>
  </form>
 </div></div>
</div>

<div class="modal fade" id="timeModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <form id="timeForm">
   <div class="modal-header"><h2 class="modal-title fs-5">Ändra tidsstämplar</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
   <div class="modal-body">
    <p class="small text-body-secondary">Tidsändring gäller hela datapunkter. Alla field-värden på de valda punkterna flyttas till den nya tiden och originalen raderas.</p>
    <div class="mb-2"><label class="form-label" for="timeMode">Läge</label>
     <select id="timeMode" class="form-select"><option value="add">Förskjut med sekunder</option><option value="set">Sätt exakt ny tid</option></select></div>
    <div class="mb-2" id="timeDeltaWrap"><label class="form-label" for="timeDelta">Förskjutning i sekunder (kan vara negativ)</label><input id="timeDelta" class="form-control" type="number" step="1" value="3600"></div>
    <div class="mb-2 d-none" id="timeFixedWrap"><label class="form-label" for="timeNewTime">Ny tid (lokal tid)</label><input id="timeNewTime" class="form-control" type="datetime-local" step="1"></div>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button type="submit" class="btn btn-primary">Förhandsgranska</button></div>
  </form>
 </div></div>
</div>

<div class="modal fade" id="measurementModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <form id="measurementForm">
   <div class="modal-header"><h2 class="modal-title fs-5">Byt measurement</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
   <div class="modal-body">
    <p class="small text-body-secondary">Alla field-värden på de valda punkterna skrivs till den nya measurementen och originalen raderas. Kollisioner blockeras.</p>
    <label class="form-label" for="newMeasurementInput">Ny measurement</label><input id="newMeasurementInput" class="form-control" maxlength="255" required>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button type="submit" class="btn btn-primary">Förhandsgranska</button></div>
  </form>
 </div></div>
</div>

<div class="modal fade" id="copyModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <form id="copyForm">
   <div class="modal-header"><h2 class="modal-title fs-5">Kopiera datapunkter</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
   <div class="modal-body">
    <p class="small text-body-secondary">Kopiorna skrivs till målet med alla field-värden. Originalen lämnas orörda. Kollisioner blockeras i förhandsgranskningen.</p>
    <div class="mb-2"><label class="form-label" for="copyTargetBucket">Mål-bucket</label><select id="copyTargetBucket" class="form-select"></select></div>
    <div class="mb-2"><label class="form-label" for="copyTargetMeasurement">Ny measurement (valfritt)</label><input id="copyTargetMeasurement" class="form-control" maxlength="255" placeholder="Behåll samma measurement"></div>
    <div class="mb-2"><label class="form-label" for="copyDelta">Tidsförskjutning i sekunder (valfritt)</label><input id="copyDelta" class="form-control" type="number" step="1" value="0"></div>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button type="submit" class="btn btn-primary">Förhandsgranska</button></div>
  </form>
 </div></div>
</div>
<?php endif; ?>

<?php if ($isAdmin): ?>
<div class="modal fade" id="rebuildDeleteModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5">Ta bort gammal measurement</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
  <div class="modal-body">
   <div class="alert alert-danger small">Detta raderar all data i den gamla measurementen – alla fields, taggar och tidpunkter. Åtgärden kan inte ångras och påverkar inte staging-measurementen.</div>
   <p class="small mb-2">Staging är aktiverad. Kontrollera datan i Utforska innan du fortsätter. Skriv <code id="rebuildDeleteExpectedName"></code> för att bekräfta.</p>
   <label class="visually-hidden" for="rebuildDeleteInput">Bekräfta measurementsnamn</label>
   <input id="rebuildDeleteInput" class="form-control" autocomplete="off" spellcheck="false">
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button id="rebuildDeleteConfirmBtn" class="btn btn-danger" type="button" disabled>Ta bort permanent</button></div>
 </div></div>
</div>

<div class="modal fade" id="deleteMeasurementModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5">Ta bort measurement</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
  <div class="modal-body">
   <div class="alert alert-danger small">Detta raderar all data i measurementen <strong id="deleteMeasurementNameLabel"></strong> i bucket <strong id="deleteMeasurementBucketLabel"></strong> – alla fields, taggar och tidpunkter. Åtgärden kan inte ångras.</div>
   <div class="alert alert-warning small"><strong>Stoppa datainsamlingen först.</strong> Om en skrivare fortsätter skicka data till measurementen återskapas den direkt efter raderingen.</div>
   <p class="small mb-2">Skriv measurementens namn <code id="deleteMeasurementExpectedName"></code> för att bekräfta.</p>
   <label class="visually-hidden" for="deleteMeasurementInput">Bekräfta measurementens namn</label>
   <input id="deleteMeasurementInput" class="form-control" autocomplete="off" spellcheck="false">
   <div class="form-check mt-2">
    <input class="form-check-input" type="checkbox" id="deleteMeasurementStopped">
    <label class="form-check-label small" for="deleteMeasurementStopped">Jag har stoppat datainsamlingen mot den här measurementen.</label>
   </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button id="deleteMeasurementConfirmBtn" class="btn btn-danger" type="button" disabled>Ta bort measurement permanent</button></div>
 </div></div>
</div>

<div class="modal fade" id="userModal" tabindex="-1" aria-hidden="true">
 <div class="modal-dialog"><div class="modal-content">
  <form id="userForm">
   <div class="modal-header"><h2 class="modal-title fs-5" id="userModalTitle">Ny användare</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
   <div class="modal-body">
    <input type="hidden" id="userId">
    <div class="mb-2"><label class="form-label" for="userUsername">Användarnamn</label><input id="userUsername" class="form-control" maxlength="64" required></div>
    <div class="mb-2"><label class="form-label" for="userRole">Roll</label>
     <select id="userRole" class="form-select"><option value="viewer">viewer – läsa och exportera</option><option value="editor">editor – redigera data</option><option value="admin">admin – full kontroll</option></select></div>
    <div class="mb-2"><label class="form-label" for="userPassword">Lösenord</label><input id="userPassword" class="form-control" type="password" autocomplete="new-password" minlength="10"><div class="form-text" id="userPasswordHint">Minst 10 tecken.</div></div>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button><button type="submit" class="btn btn-primary">Spara användare</button></div>
  </form>
 </div></div>
</div>
<?php endif; ?>

<div class="modal fade" id="previewModal" tabindex="-1" aria-labelledby="previewTitle" aria-hidden="true">
 <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5" id="previewTitle">Förhandsgranskning</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Stäng"></button></div>
  <div class="modal-body">
   <p id="previewSummary" class="mb-2"></p>
   <div id="previewCounts" class="d-flex flex-wrap gap-2 mb-3"></div>
   <div id="previewWarnings"></div>
   <div id="previewErrors"></div>
   <div id="previewChartWrap" class="mb-3 d-none"><h3 class="h6">Före och efter</h3><div class="chart-wrap chart-wrap-sm"><canvas id="previewChart"></canvas></div></div>
   <div class="table-responsive preview-table-wrap mb-2">
    <table class="table table-sm table-striped align-middle"><thead><tr><th>Åtgärd</th><th>Tid</th><th>Measurement / field</th><th>Taggar</th><th>Före</th><th>Efter / mål</th></tr></thead><tbody id="previewChangesBody"></tbody></table>
   </div>
   <div id="previewChangeNote" class="small text-body-secondary mb-3"></div>
   <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="previewAck"><label class="form-check-label" for="previewAck" id="previewAckLabel">Jag har granskat ändringarna och vill fortsätta.</label></div>
   <div class="small text-body-secondary" id="previewExpiry"></div>
  </div>
  <div class="modal-footer">
   <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Avbryt</button>
   <button type="button" class="btn btn-primary" id="previewApplyBtn" disabled>Tillämpa</button>
  </div>
 </div></div>
</div>

<div id="toastArea" class="toast-container position-fixed top-0 end-0 p-3" aria-live="polite" aria-atomic="false"></div>
<div id="busyOverlay" class="busy-overlay d-none" role="status" aria-live="polite">
 <div class="d-flex align-items-center gap-2 bg-body border rounded-3 shadow px-3 py-2"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span id="busyText">Arbetar…</span></div>
</div>

<script src="assets/vendor/jquery.min.js"></script>
<script src="assets/vendor/bootstrap.bundle.min.js"></script>
<script src="assets/vendor/chart.umd.min.js"></script>
<script src="assets/vendor/dataTables.min.js"></script>
<script src="assets/vendor/dataTables.bootstrap5.min.js"></script>
<script src="assets/app.js"></script>
</body>
</html>
