<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
?><!doctype html>
<html lang="sv">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>InfluxDB Data Manager</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/app.css" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-dark bg-dark px-3">
 <span class="navbar-brand mb-0 h1">InfluxDB <span class="text-info">Data Manager</span></span>
 <span id="connection" class="badge text-bg-secondary">Ansluter…</span>
</nav>
<main class="container-fluid py-3">
 <div id="alertArea"></div>
 <div class="row g-3">
  <aside class="col-12 col-xl-3">
   <div class="card shadow-sm">
    <div class="card-header fw-semibold">Anslutning & databas</div>
    <div class="card-body">
     <label class="form-label">Bucket</label><select id="bucket" class="form-select mb-3"></select>
     <label class="form-label">Measurement</label><select id="measurement" class="form-select mb-3"></select>
     <label class="form-label">Field (filter)</label><select id="field" class="form-select mb-3"><option value="">Alla fields</option></select>
     <label class="form-label">Från</label><input id="start" type="datetime-local" class="form-control mb-2">
     <label class="form-label">Till</label><input id="stop" type="datetime-local" class="form-control mb-3">
     <label class="form-label">Max rader</label>
     <select id="limit" class="form-select mb-3"><option>100</option><option selected>500</option><option>1000</option><option>5000</option></select>
     <button id="load" class="btn btn-primary w-100">Hämta data</button>
     <hr>
     <button class="btn btn-outline-secondary w-100 mb-2" data-bs-toggle="modal" data-bs-target="#settingsModal">Inställningar</button>
     <button id="export" class="btn btn-outline-success w-100">Exportera visade data (JSON)</button>
    </div>
   </div>
   <div class="small text-secondary mt-2">Visar endast data inom valt tidsintervall. InfluxDB är en tidsseriedatabas, inte en SQL-tabell.</div>
  </aside>
  <section class="col-12 col-xl-9">
   <div class="card shadow-sm">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
     <div><strong>Datapunkter</strong> <span id="rowCount" class="text-secondary small"></span></div>
     <button id="newPoint" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#newModal">+ Ny datapunkt</button>
    </div>
    <div class="table-responsive">
     <table class="table table-sm table-hover align-middle mb-0">
      <thead><tr><th>Tid</th><th>Field</th><th>Värde</th><th>Typ</th><th>Tags</th><th>Åtgärder</th></tr></thead>
      <tbody id="dataRows"><tr><td colspan="6" class="text-secondary p-4">Välj bucket och measurement och hämta data.</td></tr></tbody>
     </table>
    </div>
   </div>
   <div class="alert alert-warning mt-3 small">
    <strong>Viktigt:</strong> Radera tar bort hela InfluxDB-punkten (alla fields med samma measurement, tags och timestamp).
    Det går inte att radera enbart ett field via InfluxDB 2 Delete API. Redigering skriver över ett field och kan ge
    typkonflikt om shardens datatyp inte stämmer.
   </div>
  </section>
 </div>
</main>

<div class="modal fade" id="settingsModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
 <div class="modal-header"><h5 class="modal-title">InfluxDB-inställningar</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
 <div class="modal-body">
  <label class="form-label">InfluxDB URL</label><input id="cfgUrl" class="form-control mb-2" placeholder="http://192.168.1.4:8086">
  <label class="form-label">Organization (namn eller ID)</label><input id="cfgOrg" class="form-control mb-2">
  <label class="form-label">API-token</label><input id="cfgToken" type="password" class="form-control mb-2" autocomplete="new-password">
  <div class="form-text">Token sparas endast på servern. Använd helst en token med minsta nödvändiga bucket-rättigheter.</div>
 </div><div class="modal-footer"><button id="saveSettings" class="btn btn-primary">Spara och testa</button></div>
</div></div></div>

<div class="modal fade" id="editModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
 <div class="modal-header"><h5 class="modal-title">Redigera field-värde</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
 <div class="modal-body">
  <div id="editMeta" class="small text-secondary mb-2"></div>
  <label class="form-label">Nytt värde</label><input id="editValue" class="form-control">
  <label class="form-label mt-2">Datatyp vid skrivning</label>
  <select id="editType" class="form-select"><option value="float">Float</option><option value="int">Integer</option><option value="uint">Unsigned integer</option><option value="string">String</option><option value="bool">Boolean</option></select>
  <div class="form-text">Om datatypen inte är kompatibel med befintliga data kan InfluxDB neka skrivningen. Ingen automatisk radering/migrering görs.</div>
 </div><div class="modal-footer"><button id="saveEdit" class="btn btn-primary">Skriv ändring</button></div>
</div></div></div>

<div class="modal fade" id="newModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
 <div class="modal-header"><h5 class="modal-title">Skapa datapunkt</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
 <div class="modal-body">
  <label class="form-label">Measurement</label><input id="newMeasurement" class="form-control mb-2">
  <label class="form-label">Timestamp (lokal tid)</label><input id="newTime" type="datetime-local" class="form-control mb-2">
  <label class="form-label">Tags (JSON, exempel {"host":"sensor1"})</label><textarea id="newTags" class="form-control mb-2" rows="2">{}</textarea>
  <label class="form-label">Field key</label><input id="newField" class="form-control mb-2">
  <label class="form-label">Värde</label><input id="newValue" class="form-control mb-2">
  <label class="form-label">Datatyp</label><select id="newType" class="form-select"><option value="float">Float</option><option value="int">Integer</option><option value="uint">Unsigned integer</option><option value="string">String</option><option value="bool">Boolean</option></select>
 </div><div class="modal-footer"><button id="createPoint" class="btn btn-success">Skapa</button></div>
</div></div></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/app.js"></script>
</body></html>
