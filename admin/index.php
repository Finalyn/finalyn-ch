<?php
require __DIR__ . '/boot.php';
require_once __DIR__ . '/../api/agendas.php';

$today = gmdate('Y-m-d');
$d30   = gmdate('Y-m-d H:i:s', strtotime('-30 days'));

$kpi = [
    'a_venir'  => scalar($pdo, "SELECT COUNT(*) FROM bookings WHERE status='confirmed' AND slot_date >= ?", [$today]),
    'recues30' => scalar($pdo, 'SELECT COUNT(*) FROM bookings WHERE created_at >= ?', [$d30]),
    'faits'    => scalar($pdo, "SELECT COUNT(*) FROM bookings WHERE status='done'"),
    'annul30'  => scalar($pdo, "SELECT COUNT(*) FROM bookings WHERE status='cancelled' AND created_at >= ?", [$d30]),
];

$upcoming = $pdo->prepare("SELECT * FROM bookings WHERE status='confirmed' AND slot_date >= ? ORDER BY slot_date, slot_time LIMIT 6");
$upcoming->execute([$today]);
$upcoming = $upcoming->fetchAll(PDO::FETCH_ASSOC);

$recentes = $pdo->query('SELECT * FROM bookings ORDER BY id DESC LIMIT 6')->fetchAll(PDO::FETCH_ASSOC);

$agendas   = finalyn_agendas();
$personnes = finalyn_personnes();
$equipe    = finalyn_equipe_emails();

admin_header('dashboard', "Vue d'ensemble");
flash_render();
?>
<div class="adm-kpis">
  <div class="kpi"><span class="kpi-num"><?= $kpi['a_venir'] ?></span><span class="kpi-lbl">Rendez-vous à venir</span></div>
  <div class="kpi"><span class="kpi-num"><?= $kpi['recues30'] ?></span><span class="kpi-lbl">Réservations reçues sur 30 jours</span></div>
  <div class="kpi"><span class="kpi-num"><?= $kpi['faits'] ?></span><span class="kpi-lbl">Rendez-vous faits</span></div>
  <div class="kpi"><span class="kpi-num"><?= $kpi['annul30'] ?></span><span class="kpi-lbl">Annulations sur 30 jours</span></div>
</div>

<div class="adm-dash">
  <div class="adm-block">
    <div class="adm-bloc-tete">
      <h2>Prochains rendez-vous</h2>
      <a class="btn" href="calendar.php">Ouvrir le calendrier</a>
    </div>
    <?php if (!$upcoming): ?>
      <div class="card"><p class="adm-empty" style="margin:0">Aucun rendez-vous à venir pour l'instant. Partagez le lien de prise de rendez-vous pour en recevoir.</p></div>
    <?php else: ?>
      <ul class="rdv-liste">
        <?php foreach ($upcoming as $b): ?>
          <li>
            <span class="rdv-date"><b><?= h(fr_jour_court($b['slot_date'])) ?></b><span><?= h($b['slot_time']) ?><?= !empty($b['avec']) ? ' · ' . h(finalyn_duree_txt((int)$b['duree'] ?: 30)) . ' · ' . h($personnes[$b['avec']] ?? ucfirst($b['avec'])) : '' ?></span></span>
            <span class="rdv-qui"><b><?= h($b['firstname'] . ' ' . $b['lastname']) ?></b><span><?= h($b['company']) ?> · <a href="mailto:<?= h($b['email']) ?>" style="color:inherit"><?= h($b['email']) ?></a></span></span>
            <?php if (($b['lang'] ?? '') === 'en'): ?><span class="badge" title="Réservé depuis la version anglaise du site">Anglais</span><?php else: ?><span></span><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>

  <div class="adm-block">
    <div class="adm-bloc-tete"><h2>Raccourcis</h2></div>
    <div class="card raccourcis">
      <div class="raccourci">
        <h3>Liens à partager</h3>
        <p>Ils ouvrent le site directement sur la prise de rendez-vous : avec toute l'équipe, ou avec une seule personne.</p>
        <div class="liens-rdv">
          <div class="lien-rdv">
            <span class="lien-rdv-qui">Toute l'équipe</span>
            <div class="lien-partage"><code id="lien-rdv"><?= h(finalyn_personne_lien('')) ?></code><button class="btn" type="button" data-copier="lien-rdv">Copier</button></div>
          </div>
          <?php foreach ($personnes as $slug => $prenom): ?>
            <div class="lien-rdv">
              <span class="lien-rdv-qui"><?= h($prenom) ?></span>
              <div class="lien-partage"><code id="lien-rdv-<?= h($slug) ?>"><?= h(finalyn_personne_lien($slug)) ?></code><button class="btn" type="button" data-copier="lien-rdv-<?= h($slug) ?>">Copier</button></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="raccourci">
        <h3>Les rendez-vous dans votre agenda</h3>
        <p>Abonnez-vous une fois : chaque réservation arrive toute seule dans votre agenda. <a href="calendar.php#abonnement">S'abonner</a></p>
      </div>
      <div class="raccourci">
        <h3>Agendas reliés</h3>
        <?php if (!$agendas): ?>
          <p>Aucun agenda relié : le site propose tous les créneaux ouverts. <a href="calendar.php#agendas">Relier un agenda</a></p>
        <?php else: ?>
          <ul class="etat-liste">
            <?php foreach ($agendas as $ag): ?>
              <li><span class="point <?= $ag['url'] !== '' ? 'ok' : '' ?>"></span><?= h($ag['nom']) ?> <span class="muted">· <?= $ag['url'] !== '' ? 'relié' : 'pas encore relié' ?></span></li>
            <?php endforeach; ?>
          </ul>
          <p style="margin-top:8px"><a href="calendar.php#agendas">Gérer les agendas</a></p>
        <?php endif; ?>
      </div>
      <div class="raccourci">
        <h3>Qui reçoit les réservations</h3>
        <ul class="etat-liste">
          <?php foreach ($equipe as $e): ?><li><span class="point ok"></span><?= h($e) ?></li><?php endforeach; ?>
        </ul>
        <p style="margin-top:8px"><a href="calendar.php#destinataires">Modifier</a></p>
      </div>
    </div>
  </div>
</div>

<div class="adm-block">
  <div class="adm-bloc-tete"><h2>Dernières réservations reçues</h2></div>
  <?php if (!$recentes): ?>
    <div class="card"><p class="adm-empty" style="margin:0">Aucune réservation pour l'instant.</p></div>
  <?php else: ?>
  <div class="adm-table-wrap">
    <table class="adm-table">
      <thead><tr><th>Personne</th><th>Créneau</th><th>Statut</th><th class="cache-mobile">Reçue le</th></tr></thead>
      <tbody>
      <?php foreach ($recentes as $b): ?>
        <tr class="status-<?= h($b['status']) ?>">
          <td><?= h($b['firstname'] . ' ' . $b['lastname']) ?><span class="sous"><?= h($b['company']) ?></span></td>
          <td><?= h(fr_jour_court($b['slot_date'])) ?> · <?= h($b['slot_time']) ?><?php if (!empty($b['avec'])): ?><span class="sous"><?= h(finalyn_duree_txt((int)$b['duree'] ?: 30)) ?> avec <?= h($personnes[$b['avec']] ?? ucfirst($b['avec'])) ?></span><?php endif; ?></td>
          <td><?= statut_badge($b['status']) ?></td>
          <td class="cache-mobile muted"><?= fr_dt($b['created_at']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php
$scripts = '<script>document.querySelectorAll("[data-copier]").forEach(function(b){b.addEventListener("click",function(){'
. 'var t=document.getElementById(b.dataset.copier).textContent;'
. 'navigator.clipboard.writeText(t).then(function(){b.textContent="Copié";setTimeout(function(){b.textContent="Copier"},1600);});});});</script>';
admin_footer($scripts);
