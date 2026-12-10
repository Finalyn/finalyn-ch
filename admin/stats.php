<?php
require __DIR__ . '/boot.php';

$d30   = gmdate('Y-m-d H:i:s', strtotime('-29 days'));
$since = gmdate('Y-m-d', strtotime('-29 days')) . ' 00:00:00';

// ---- Reservations ----
$book30   = scalar($pdo, 'SELECT COUNT(*) FROM bookings WHERE created_at >= ?', [$d30]);
$bookAll  = scalar($pdo, 'SELECT COUNT(*) FROM bookings');
$doneAll  = scalar($pdo, "SELECT COUNT(*) FROM bookings WHERE status='done'");
$cancAll  = scalar($pdo, "SELECT COUNT(*) FROM bookings WHERE status='cancelled'");
$tauxAnnul = $bookAll > 0 ? round($cancAll / $bookAll * 100) : 0;

$bk = $pdo->prepare("SELECT substr(created_at,1,10) d, COUNT(*) c FROM bookings WHERE created_at >= ? GROUP BY d");
$bk->execute([$since]); $bkMap = $bk->fetchAll(PDO::FETCH_KEY_PAIR);
$labels = []; $books = [];
for ($i = 29; $i >= 0; $i--) {
    $day = gmdate('Y-m-d', strtotime("-$i days"));
    $labels[] = substr($day, 8, 2) . '.' . substr($day, 5, 2);
    $books[]  = (int)($bkMap[$day] ?? 0);
}

$st = $pdo->query("SELECT status, COUNT(*) c FROM bookings GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$statusData = [(int)($st['confirmed'] ?? 0), (int)($st['done'] ?? 0), (int)($st['cancelled'] ?? 0)];

// Heures et jours les plus demandes (hors annulations)
$sl = $pdo->query("SELECT slot_time, COUNT(*) c FROM bookings WHERE status != 'cancelled' GROUP BY slot_time ORDER BY slot_time")->fetchAll(PDO::FETCH_ASSOC);
$slotLabels = array_column($sl, 'slot_time');
$slotData = array_map('intval', array_column($sl, 'c'));
$jr = $pdo->query("SELECT strftime('%w', slot_date) w, COUNT(*) c FROM bookings WHERE status != 'cancelled' GROUP BY w")->fetchAll(PDO::FETCH_KEY_PAIR);
$jourOrdre = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 0 => 'Dim'];
$jourLabels = array_values($jourOrdre); $jourData = [];
foreach (array_keys($jourOrdre) as $k) { $jourData[] = (int)($jr[(string)$k] ?? 0); }

$comp = $pdo->query("SELECT company, COUNT(*) c FROM bookings WHERE status != 'cancelled' AND company != '' GROUP BY company ORDER BY c DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
$langEn = scalar($pdo, "SELECT COUNT(*) FROM bookings WHERE lang = 'en'");

// ---- Visites (mesurees par l'ancien site seulement) ----
$views30 = scalar($pdo, 'SELECT COUNT(*) FROM pageviews WHERE created_at >= ?', [$d30]);
$viewsAll = scalar($pdo, 'SELECT COUNT(*) FROM pageviews');
$derniere = $pdo->query('SELECT MAX(created_at) FROM pageviews')->fetchColumn();
$topPages = $pdo->prepare("SELECT path, COUNT(*) c FROM pageviews WHERE created_at >= ? GROUP BY path ORDER BY c DESC LIMIT 8");
$topPages->execute([$d30]); $topPages = $topPages->fetchAll(PDO::FETCH_ASSOC);
$refRows = $pdo->prepare("SELECT referrer, COUNT(*) c FROM pageviews WHERE referrer != '' AND created_at >= ? GROUP BY referrer");
$refRows->execute([$d30]);
$hosts = [];
foreach ($refRows->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $host = parse_url($r['referrer'], PHP_URL_HOST) ?: $r['referrer'];
    if ($host === 'localhost' || strpos($host, 'finalyn') !== false) continue;
    $hosts[$host] = ($hosts[$host] ?? 0) + (int)$r['c'];
}
arsort($hosts); $topRef = array_slice($hosts, 0, 8, true);

admin_header('stats', 'Statistiques');
flash_render();
?>
<div class="adm-kpis">
  <div class="kpi"><span class="kpi-num"><?= $book30 ?></span><span class="kpi-lbl">Réservations sur 30 jours</span></div>
  <div class="kpi"><span class="kpi-num"><?= $bookAll ?></span><span class="kpi-lbl">Réservations au total</span></div>
  <div class="kpi"><span class="kpi-num"><?= $doneAll ?></span><span class="kpi-lbl">Rendez-vous faits</span></div>
  <div class="kpi"><span class="kpi-num"><?= $tauxAnnul ?> %</span><span class="kpi-lbl">Taux d'annulation</span></div>
</div>

<div class="adm-block">
  <div class="adm-bloc-tete"><h2>Réservations reçues sur 30 jours</h2></div>
  <div class="chart-wrap"><canvas id="chartBooks" role="img" aria-label="Réservations reçues par jour sur 30 jours"></canvas></div>
</div>

<div class="adm-block adm-cols">
  <div><div class="adm-bloc-tete"><h2>Heures les plus demandées</h2></div>
    <?php if ($slotData): ?><div class="chart-wrap"><canvas id="chartSlots" role="img" aria-label="Réservations par heure"></canvas></div>
    <?php else: ?><div class="card"><p class="adm-empty" style="margin:0">Pas encore de réservation.</p></div><?php endif; ?>
  </div>
  <div><div class="adm-bloc-tete"><h2>Jours les plus demandés</h2></div>
    <?php if (array_sum($jourData)): ?><div class="chart-wrap"><canvas id="chartJours" role="img" aria-label="Réservations par jour de la semaine"></canvas></div>
    <?php else: ?><div class="card"><p class="adm-empty" style="margin:0">Pas encore de réservation.</p></div><?php endif; ?>
  </div>
</div>

<div class="adm-block adm-cols">
  <div>
    <div class="adm-bloc-tete"><h2>Statut des réservations</h2></div>
    <ol class="adm-rank">
      <li><span class="rk-path"><?= statut_badge('confirmed') ?> à venir ou passées sans suite</span><span class="rk-c"><?= $statusData[0] ?></span></li>
      <li><span class="rk-path"><?= statut_badge('done') ?> rendez-vous faits</span><span class="rk-c"><?= $statusData[1] ?></span></li>
      <li><span class="rk-path"><?= statut_badge('cancelled') ?> par vous ou par le client</span><span class="rk-c"><?= $statusData[2] ?></span></li>
      <li><span class="rk-path">Réservées depuis la version anglaise</span><span class="rk-c"><?= $langEn ?></span></li>
    </ol>
  </div>
  <div>
    <div class="adm-bloc-tete"><h2>Entreprises ayant réservé</h2></div>
    <?php if (!$comp): ?><div class="card"><p class="adm-empty" style="margin:0">Aucune réservation pour l'instant.</p></div><?php else: ?>
    <ol class="adm-rank"><?php foreach ($comp as $r): ?><li><span class="rk-path"><?= h($r['company']) ?></span><span class="rk-c"><?= (int)$r['c'] ?></span></li><?php endforeach; ?></ol>
    <?php endif; ?>
  </div>
</div>

<div class="adm-block card">
  <h2>Visites du site</h2>
  <p class="field-help">Le nouveau site ne mesure pas les visites : sa page de confidentialité promet de ne le faire qu'avec l'accord du visiteur, et il n'y a pas de bandeau de consentement pour l'instant.
    <?= $viewsAll ? 'Les chiffres ci-dessous viennent de l\'ancien site' . ($derniere ? ', dernière visite comptée le ' . h(fr_dt($derniere)) : '') . '.' : '' ?></p>
  <?php if ($viewsAll): ?>
  <div class="adm-cols" style="margin-top:18px">
    <div>
      <h3>Pages les plus vues (30 jours, <?= $views30 ?> vues)</h3>
      <?php if (!$topPages): ?><p class="adm-empty">Aucune vue sur 30 jours.</p><?php else: ?>
      <ol class="adm-rank" style="background:var(--soft)"><?php foreach ($topPages as $r): ?><li><span class="rk-path"><?= h($r['path']) ?></span><span class="rk-c"><?= (int)$r['c'] ?></span></li><?php endforeach; ?></ol>
      <?php endif; ?>
    </div>
    <div>
      <h3>Sites qui envoient des visiteurs</h3>
      <?php if (!$topRef): ?><p class="adm-empty">Aucun sur 30 jours.</p><?php else: ?>
      <ol class="adm-rank" style="background:var(--soft)"><?php foreach ($topRef as $host => $c): ?><li><span class="rk-path"><?= h($host) ?></span><span class="rk-c"><?= (int)$c ?></span></li><?php endforeach; ?></ol>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php
// Graphiques en noir sur blanc, une seule série chacun, grille discrète (DA du site)
$scripts = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script><script>(function(){if(!window.Chart)return;'
. 'Chart.defaults.font.family="Inter, system-ui, sans-serif";Chart.defaults.font.size=12;Chart.defaults.color="#96969d";'
. 'var opts={responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false},tooltip:{backgroundColor:"#0b0b0c",padding:10,cornerRadius:10,displayColors:false}},'
. 'scales:{y:{beginAtZero:true,ticks:{precision:0},grid:{color:"#ececef"},border:{display:false}},x:{grid:{display:false},border:{color:"#ececef"},ticks:{maxTicksLimit:10,autoSkip:true}}}};'
. 'function barres(id,labels,data){var c=document.getElementById(id);if(c)new Chart(c,{type:"bar",data:{labels:labels,datasets:[{label:"Réservations",data:data,backgroundColor:"#0b0b0c",borderRadius:{topLeft:4,topRight:4},borderSkipped:"bottom",maxBarThickness:28}]},options:opts});}'
. 'barres("chartBooks",' . json_encode($labels) . ',' . json_encode($books) . ');'
. ($slotData ? 'barres("chartSlots",' . json_encode($slotLabels) . ',' . json_encode($slotData) . ');' : '')
. (array_sum($jourData) ? 'barres("chartJours",' . json_encode($jourLabels) . ',' . json_encode($jourData) . ');' : '')
. '})();</script>';
admin_footer($scripts);
