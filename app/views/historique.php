      <!-- History Page -->
      <div id="page-history" class="page <?= $page == 'historique' ? 'active' : '' ?>">
        <div class="page-header">
          <h2>Historique des ventes</h2>
        </div>
<?php
/*
 * ══ PAGINATION SERVEUR ═══════════════════════════════════════════════════
 *
 * ⚠️ La page NE rend plus TOUTES les ventes : elle rend UNE page de 50
 *    lignes, et le filtre est appliqué CÔTÉ SERVEUR.
 *
 *    L'ancien filtre DOM parcourait chaque <tr> (3 lectures de dataset
 *    par ligne) à CHAQUE frappe : à 36 500 ventes, cela fait 109 500
 *    opérations DOM par caractère tapé.
 *
 * DEUX MODES :
 *   - `keyset` (défaut) : la page suivante repart du dernier couple
 *     (date, id) affiché. Coût constant quelle que soit la profondeur.
 *     Le couple est porté par l'URL → la page reste partageable et le
 *     bouton « Précédent » du navigateur reste cohérent.
 *   - `offset` : `?mode=offset&offset=N` pour un lien profond vers une
 *     page précise (coût non constant : 43,7 ms à OFFSET 4 950).
 *
 * ⚠️ Le « Précédent » d'un keyset n'est pas calculable : on ne connaît
 *    que la borne BASSE de la page courante. On ne propose donc que
 *    « Première » et « Suivant » — comme la page des lots
 *    (`app/views/produits-lots.php`), qui a le même contrat.
 */
$filtres  = $filtres ?? [];
$search   = $filtres['search'] ?? '';
$dateSel  = $filtres['date'] ?? '';
$vendeurSel = $filtres['vendeur_id'] ?? null;
$mode     = $mode ?? 'keyset';
$limit    = max(10, min(200, (int)($limit ?? 50)));
$offset   = max(0, (int)($offset ?? 0));
$pageNum  = max(1, (int)($pageNum ?? 1));
$nbPages  = max(1, (int)($nbPages ?? 1));
$total    = (int)($total ?? 0);
$nextCursor = $nextCursor ?? null;
$shopFilter = $shopFilter ?? null;
$cursorDate = $cursorDate ?? null;
$cursorId   = $cursorId ?? null;
$repliInfixe = $repliInfixe ?? false;

/**
 * Construit l'URL de la page avec des surcharges.
 *
 * En mode keyset, les surcharges de PAGINATION remplacent le curseur ;
 * en mode offset, elles remplacent l'offset. Les FILTRES sont conservés
 * (changer de page ne doit pas perdre le filtre).
 */
$qsBase = function (array $overrides = []) use (
    $search, $dateSel, $vendeurSel, $mode, $limit, $offset,
    $cursorDate, $cursorId, $shopFilter, $pageNum
) {
    $params = [];
    if ($search !== '')    { $params['search'] = $search; }
    if ($dateSel !== '')   { $params['date'] = $dateSel; }
    if ($vendeurSel)      { $params['vendeur_id'] = (int)$vendeurSel; }
    if ($shopFilter)      { $params['shop_id'] = (int)$shopFilter; }
    if ($limit !== 50)    { $params['limit'] = $limit; }

    if ($mode === 'offset') {
        $params['mode'] = 'offset';
        $params['offset'] = (int)($overrides['offset'] ?? $offset);
    } else {
        // Keyset : le curseur est la borne basse de la page affichée.
        if (!empty($overrides['sans_curseur'])) {
            // « Première » : on repart de la page 1, sans curseur.
            unset($params['cursor_date'], $params['cursor_id'], $params['page']);
        } elseif (isset($overrides['cursor_date']) && isset($overrides['cursor_id'])) {
            $params['cursor_date'] = $overrides['cursor_date'];
            $params['cursor_id'] = (int)$overrides['cursor_id'];
            // Le numéro de page est INDICATIF en keyset (il n'est pas
            // calculable sans parcourir les pages) : il est transmis
            // pour que l'affichage reste cohérent d'une page à l'autre.
            if (isset($overrides['page'])) {
                $params['page'] = (int) $overrides['page'];
            }
        } elseif (isset($overrides['page']) && (int)$overrides['page'] > 1) {
            // Un lien « page N » n'a pas de borne : on bascule en offset.
            $params['mode'] = 'offset';
            $params['offset'] = ((int)$overrides['page'] - 1) * $limit;
        }
    }

    return '/historique' . ($params ? '?' . http_build_query($params) : '');
};

// L'URL du formulaire de filtres : on repart de la page 1.
// ⚠️ Le formulaire est un <form method="GET"> natif : l'URL est construite
//    par le navigateur, il n'y a pas de constructeur d'URL ici.
?>
        <!-- ⚠️ Les filtres sont un <form> en GET : la requête est dans
             l'URL, donc la page reste partageable et le bouton
             « Précédent » du navigateur reste cohérent. -->
        <form class="filters-bar" method="GET" action="/historique" id="history-filters">
          <input type="text" name="search" id="invoice-search" placeholder="Rechercher par N° facture..."
                 value="<?= htmlspecialchars($search) ?>">
          <input type="date" name="date" id="date-filter"
                 value="<?= htmlspecialchars($dateSel) ?>">
          <select name="vendeur_id" id="seller-filter">
            <option value="">Tous les vendeurs</option>
            <?php foreach (($vendeurs ?? []) as $v): ?>
              <option value="<?= (int)$v['id'] ?>" <?= ((int)$vendeurSel === (int)$v['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($v['nom']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if (($_SESSION['role'] ?? '') === 'super_admin'): ?>
            <select name="shop_id" id="history-shop-filter">
              <option value="">Toutes les boutiques</option>
              <?php foreach (($shops ?? []) as $sh): ?>
                <option value="<?= (int)$sh['id'] ?>" <?= ((int)$shopFilter === (int)$sh['id']) ? 'selected' : '' ?>>
                  <?= htmlspecialchars($sh['nom']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
          <button type="submit" class="btn btn-secondary btn-small">Filtrer</button>
          <button class="btn btn-secondary btn-small" id="export-history-csv" onclick="exportHistoryCSV()" title="Exporter le rapport en CSV">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle; margin-right:4px;">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
              <polyline points="7 10 12 15 17 10"></polyline>
              <line x1="12" y1="15" x2="12" y2="3"></line>
            </svg>
            CSV
          </button>
        </form>
        <div class="table-container">
          <table class="data-table" style="width:100%; border-collapse:collapse;">
            <thead>
              <tr>
                <th>N Facture</th>
                <th>Date</th>
                <th>Vendeur</th>
                <th>Total</th>
                <th>codeDEFDGI</th>
                <th>Compteur</th>
                <th>NIM</th>
                <th>QR Code</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($ventes)): ?>
                <tr>
                  <td colspan="9" style="text-align:center; padding:1rem;">
                    <?= $search !== '' || $dateSel !== '' || $vendeurSel
                        ? 'Aucune vente ne correspond aux filtres.'
                        : 'Aucune vente enregistrée.' ?>
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($ventes as $v): ?>
                  <tr data-invoice="<?= htmlspecialchars($v['numero_facture']) ?>"
                    data-date="<?= date('Y-m-d', strtotime($v['date'])) ?>"
                    data-seller="<?= htmlspecialchars($v['nom_vendeur']) ?>"
                    style="border-bottom:1px solid #eee;">
                    <td data-label="N° Facture" style="padding:0.75rem;"><?= htmlspecialchars($v['numero_facture']) ?></td>
                    <td data-label="Date" style="padding:0.75rem;"><?= date('d/m/Y H:i', strtotime($v['date'])) ?></td>
                    <td data-label="Vendeur" style="padding:0.75rem;"><?= htmlspecialchars($v['nom_vendeur']) ?></td>
                    <td data-label="Total" style="padding:0.75rem;"><strong><?= number_format($v['total'], 2) ?> Fc</strong></td>
                    <td data-label="codeDEFDGI" style="padding:0.75rem;">
                      <?php if (!empty($v['codeDEFDGI'])): ?>
                        <span class="badge badge-success" title="codeDEFDGI"><?= htmlspecialchars($v['codeDEFDGI']) ?></span>
                      <?php elseif (($v['dgi_status'] ?? '') === 'pending'): ?>
                        <span class="badge" style="background:#fef3c7; color:#92400e; cursor:pointer;"
                          title="Facture en attente de résolution DGI (la DGI était indisponible à l'émission). Cliquer pour relancer la synchronisation."
                          onclick="resyncDgi(<?= (int)$v['id'] ?>, this)">
                          En attente DGI
                        </span>
                      <?php else: ?>
                        <span style="color:#999; font-size:0.85em;">-</span>
                      <?php endif; ?>
                    </td>
                    <td data-label="Compteur" style="padding:0.75rem; font-size:0.85em; word-break:break-all;">
                      <?php if (!empty($v['counters'])): ?>
                        <span title="<?= htmlspecialchars($v['counters']) ?>"><?= htmlspecialchars($v['counters']) ?></span>
                      <?php else: ?>
                        <span style="color:#999; font-size:0.85em;">-</span>
                      <?php endif; ?>
                    </td>
                    <td data-label="NIM" style="padding:0.75rem; font-size:0.85em; word-break:break-all;">
                      <?php if (!empty($v['nim'])): ?>
                        <span class="badge badge-info" title="NIM"><?= htmlspecialchars($v['nim']) ?></span>
                      <?php else: ?>
                        <span style="color:#999; font-size:0.85em;">-</span>
                      <?php endif; ?>
                    </td>
                    <td data-label="QR Code" style="padding:0.75rem; font-size:0.85em; word-break:break-all;">
                      <?php if (!empty($v['qrCode'])): ?>
                        <span title="<?= htmlspecialchars($v['qrCode']) ?>"><?= htmlspecialchars(substr($v['qrCode'], 0, 20)) ?><?= strlen($v['qrCode']) > 20 ? '...' : '' ?></span>
                      <?php else: ?>
                        <span style="color:#999; font-size:0.85em;">-</span>
                      <?php endif; ?>
                    </td>
                    <td data-label="Actions" style="padding:0.75rem;">
                      <button class="btn btn-ghost btn-small" onclick="viewSaleDetails(<?= (int)$v['id'] ?>)" title="Voir les détails">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                          <circle cx="12" cy="12" r="10"></circle>
                          <line x1="12" y1="16" x2="12" y2="12"></line>
                          <line x1="12" y1="8" x2="12.01" y2="8"></line>
                        </svg>
                      </button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <!-- ══ PAGINATION ══════════════════════════════════════════════
             ⚠️ Serveur-side : la page ne contient qu'une page de ventes.
             À 36 500 ventes, le rendu de TOUTES les lignes produisait
             36 Mo de HTML et un DOM de 36 500 <tr>. -->
        <?php
        // ⚠️ L'intervalle affiché (« 51–71 ») dépend du mode :
        //    - en offset, on CONNAIT la position (l'offset est dans l'URL) ;
        //    - en keyset, on ne connaît QUE le nombre de lignes rendues :
        //      la position exacte est inconnue (c'est le prix du keyset).
        //      On affiche donc le RANG approximatif, sans mentir sur les
        //      bornes : « 21 ventes affichées » plutôt que « 1–21 ».
        $nbLignes = count($ventes);
        $enKeyset = ($mode !== 'offset');
        if ($enKeyset) {
            $debut = 0;
            $fin   = $nbLignes;
        } else {
            $debut = $nbLignes > 0 ? $offset + 1 : 0;
            $fin   = $offset + $nbLignes;
        }
        // ⚠️ En keyset, l'OFFSET n'est pas connu (la page courante n'a
        //    pas d'offset). On ne peut donc pas proposer « Précédent »
        //    par un offset : on propose « Première » (qui repart de la
        //    page 1 sans curseur) et « Suivant ».
        //
        //    C'est le même contrat que la page des lots
        //    (`app/views/produits-lots.php`), qui empile les bornes en
        //    JavaScript. Ici le curseur est dans l'URL : le bouton
        //    « Précédent » du navigateur fait le même travail, et la
        //    page reste partageable.
        $aSuivant    = $nextCursor !== null && $nbLignes >= $limit;
        $aPrecedent  = $enKeyset ? ($pageNum > 1) : ($offset > 0);
        // « Première » : en keyset, on repart de la page 1 SANS curseur
        // (le curseur de la page courante mènerait à la page 2).
        $premiereUrl = $enKeyset
            ? $qsBase(['sans_curseur' => true])
            : $qsBase(['offset' => 0, 'page' => 1]);

        // ── Boutons numérotés (comme /caisse) ─────────────────────────
        //
        // ⚠️ SAUTER À UNE PAGE IMPOSE LE MODE OFFSET : le keyset ne peut
        //    pas atteindre une page arbitraire (il ne connaît que la
        //    borne basse de la page précédente). Les boutons numérotés
        //    basculent donc en `mode=offset` — mesuré : 43,7 ms à
        //    OFFSET 4 950 (acceptable pour un saut ponctuel).
        //
        // La liste affichée est « intelligente » (comme `posCart.
        // renderPagination()`) : 1, …, voisins, …, dernière.
        //
        // ⚠️ Le calcul des voisins est ENCORE une fois de plus un piège :
        //    `min($nbPages - 1, $pageNum + 1)` borne la FIN, mais si
        //    $pageNum est au-delà de $nbPages - 1, la borne de DÉBUT
        //    (`max(2, $pageNum - 1)`) peut dépasser la borne de fin, et la
        //    boucle ne s'exécute AUCUNE fois → il ne reste que « 1 » et
        //    « dernière », et la page courante disparaît.
        //    On borne donc le voisinage des deux côtés, et on garantit
        //    que la page courante est toujours présente.
        $pagesAffichees = [];
        if ($nbPages > 1) {
            $voisinage = 1;                       // page ± 1
            $debutVoisins = max(2, $pageNum - $voisinage);
            $finVoisins   = min($nbPages - 1, $pageNum + $voisinage);
            if ($finVoisins < $debutVoisins) {
                // La page courante est la dernière (ou la première) :
                // on montre les voisins d'un seul côté.
                $finVoisins = $debutVoisins;
            }

            $pagesAffichees = [$pageNum];
            for ($i = $debutVoisins; $i <= $finVoisins; $i++) {
                $pagesAffichees[] = $i;
            }
            if ($pageNum !== 1) {
                $pagesAffichees[] = 1;
            }
            if ($pageNum !== $nbPages) {
                $pagesAffichees[] = $nbPages;
            }
            $pagesAffichees = array_values(array_unique($pagesAffichees));
            sort($pagesAffichees);
        }
        $urlPage = function (int $num) use ($search, $dateSel, $vendeurSel, $shopFilter, $limit) {
            $p = [];
            if ($search !== '')   { $p['search'] = $search; }
            if ($dateSel !== '')  { $p['date'] = $dateSel; }
            if ($vendeurSel)     { $p['vendeur_id'] = (int)$vendeurSel; }
            if ($shopFilter)     { $p['shop_id'] = (int)$shopFilter; }
            if ($limit !== 50)   { $p['limit'] = $limit; }
            $p['mode'] = 'offset';
            $p['page'] = $num;
            return '/historique?' . http_build_query($p);
        };
        ?>
        <div class="products-pagination">
          <div class="pagination-info">
            <?php if ($total > 0): ?>
              <?php if ($enKeyset): ?>
                <?= number_format($fin) ?> vente<?= $fin > 1 ? 's' : '' ?> affichée<?= $fin > 1 ? 's' : '' ?>
                sur <?= number_format($total) ?>
              <?php else: ?>
                <?= number_format($debut) ?>–<?= number_format($fin) ?>
                sur <?= number_format($total) ?> vente<?= $total > 1 ? 's' : '' ?>
              <?php endif; ?>
              <?php if (!empty($repliInfixe)): ?>
                <span title="La recherche a été élargie à tous les numéros de facture contenant « <?= htmlspecialchars($search) ?> »." style="cursor:help;">*</span>
              <?php endif; ?>
            <?php else: ?>
              Aucune vente
            <?php endif; ?>
          </div>
          <?php if ($nbPages > 1 || $aSuivant): ?>
            <div class="pagination-buttons">
              <a class="btn btn-small<?= $aPrecedent ? '' : ' is-disabled' ?>"
                 href="<?= htmlspecialchars($premiereUrl) ?>"
                 title="Première page"
                 <?= $aPrecedent ? '' : 'aria-disabled="true" tabindex="-1"' ?>>&laquo; Première</a>
              <?php if (!$enKeyset): ?>
                <a class="btn btn-small<?= $offset > 0 ? '' : ' is-disabled' ?>"
                   href="<?= htmlspecialchars($qsBase(['offset' => max(0, $offset - $limit)])) ?>"
                   title="Page précédente"
                   <?= $offset > 0 ? '' : 'aria-disabled="true" tabindex="-1"' ?>>&lsaquo; Précédent</a>
              <?php endif; ?>

              <!-- ⚠️ BOUTONS NUMÉROTÉS (comme /caisse) : la liste est
                   « intelligente » — 1, …, page ± 1, …, dernière.
                   Ils basculent en mode OFFSET (le keyset ne peut pas
                   sauter à une page arbitraire). -->
              <?php if ($nbPages > 1): ?>
                <span class="pagination-numbers">
                  <?php
                  $precedentNum = 0;
                  foreach ($pagesAffichees as $numPage):
                      if ($numPage - $precedentNum > 1):
                          echo '<span class="page-ellipsis">&hellip;</span>';
                      endif;
                      $estActive = ($numPage === $pageNum);
                      ?>
                      <a class="page-btn<?= $estActive ? ' active' : '' ?>"
                         href="<?= htmlspecialchars($urlPage($numPage)) ?>"
                         title="Aller à la page <?= $numPage ?>"
                         <?= $estActive ? 'aria-current="page"' : '' ?>><?= $numPage ?></a>
                      <?php
                      $precedentNum = $numPage;
                  endforeach;
                  ?>
                </span>
              <?php endif; ?>

              <span class="pagination-page">Page <?= number_format($pageNum) ?> / <?= number_format($nbPages) ?></span>
              <a class="btn btn-small<?= $aSuivant ? '' : ' is-disabled' ?>"
                 href="<?= htmlspecialchars($aSuivant ? $qsBase([
                     'cursor_date' => $nextCursor['date'],
                     'cursor_id'   => $nextCursor['id'],
                     'page'        => $pageNum + 1,
                 ]) : $qsBase()) ?>"
                 title="Page suivante"
                 <?= $aSuivant ? '' : 'aria-disabled="true" tabindex="-1"' ?>>Suivant &rsaquo;</a>
              <?php if (!$enKeyset): ?>
                <a class="btn btn-small"
                   href="<?= htmlspecialchars($qsBase(['offset' => ($nbPages - 1) * $limit])) ?>"
                   title="Dernière page">Dernière &raquo;</a>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <!-- ══ ALLER À LA PAGE ═══════════════════════════════════════
               Un champ pour sauter directement à une page (comme le
               sélecteur de page de /caisse, mais en saisie libre).

               ⚠️ Le saut utilise le mode OFFSET : le keyset ne peut pas
                  atteindre une page arbitraire. -->
          <?php if ($nbPages > 1): ?>
            <form class="pagination-jump" method="GET" action="/historique">
              <?php if ($search !== '')   { ?><input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>"><?php } ?>
              <?php if ($dateSel !== '')  { ?><input type="hidden" name="date" value="<?= htmlspecialchars($dateSel) ?>"><?php } ?>
              <?php if ($vendeurSel)     { ?><input type="hidden" name="vendeur_id" value="<?= (int)$vendeurSel ?>"><?php } ?>
              <?php if ($shopFilter)     { ?><input type="hidden" name="shop_id" value="<?= (int)$shopFilter ?>"><?php } ?>
              <?php if ($limit !== 50)   { ?><input type="hidden" name="limit" value="<?= (int)$limit ?>"><?php } ?>
              <input type="hidden" name="mode" value="offset">
              <label for="history-page-jump">Page</label>
              <input type="number" name="page" id="history-page-jump"
                     min="1" max="<?= (int)$nbPages ?>" value="<?= (int)$pageNum ?>"
                     inputmode="numeric" title="Numéro de page (1 à <?= (int)$nbPages ?>)">
              <span class="pagination-jump-total">sur <?= (int)$nbPages ?></span>
              <button type="submit" class="btn btn-small btn-secondary">Aller</button>
            </form>
          <?php endif; ?>
        </div>
      </div>

      <!-- Archives Section -->
      <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'])): ?>
        <div class="card" style="margin-top:1.5rem">
          <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
            <h3>Archives (ventes > 3 mois)</h3>
            <button class="btn btn-small btn-secondary" onclick="loadArchives()" id="btn-load-archives">Charger les archives</button>
          </div>
          <div class="card-body">
            <div id="archives-container" style="display:none">
              <div class="table-container">
                <table class="data-table" style="width:100%">
                  <thead>
                    <tr>
                      <th>N° Facture</th>
                      <th>Date</th>
                      <th>Vendeur</th>
                      <th>Client</th>
                      <th>Total</th>
                    </tr>
                  </thead>
                  <tbody id="archives-tbody">
                  </tbody>
                </table>
              </div>
              <div class="products-pagination" id="archives-pagination" style="display:none">
                <div class="pagination-info" id="archives-range"></div>
                <div class="pagination-buttons">
                  <button class="btn btn-small" id="archives-first" type="button" title="Première page">&laquo; Première</button>
                  <button class="btn btn-small" id="archives-prev" type="button" title="Page précédente">&lsaquo; Précédent</button>
                  <span class="pagination-page" id="archives-page">Page 1</span>
                  <button class="btn btn-small" id="archives-next" type="button" title="Page suivante">Suivant &rsaquo;</button>
                </div>
              </div>
            </div>
            <div id="archives-empty" class="empty-state">Cliquez sur "Charger les archives" pour voir les ventes archivées.</div>
          </div>
        </div>
        <script>
          /*
           * ARCHIVES — pagination keyset, comme la page des lots.
           *
           * ⚠️ Avant, l'endpoint renvoyait 100 lignes en UN SEUL coup et la
           *    liste s'arrêtait là : les archives au-delà de la 100e ligne
           *    étaient INVISIBLES (troncature silencieuse). Le serveur
           *    renvoie maintenant une page + la borne de la suivante.
           */
          (function () {
            'use strict';

            var PAGE_SIZE = 50;
            var etat = {
              bornes: [],
              pageCourante: 1,
              total: 0,
              chargement: false
            };

            function urlArchives(params) {
              var base = APP_URL + '/api/ventes/archives';
              var qs = [];
              if (params.limit) qs.push('limit=' + params.limit);
              if (params.cursor_date) qs.push('cursor_date=' + encodeURIComponent(params.cursor_date));
              if (params.cursor_id) qs.push('cursor_id=' + encodeURIComponent(params.cursor_id));
              return base + (qs.length ? '?' + qs.join('&') : '');
            }

            function escapeHtml(s) {
              return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            }

            function rendreLigne(a) {
              return '<tr>' +
                '<td style="padding:.75rem">' + escapeHtml(a.numero_facture || '-') + '</td>' +
                '<td style="padding:.75rem">' + (a.date ? escapeHtml(new Date(a.date).toLocaleDateString('fr-FR')) : '-') + '</td>' +
                '<td style="padding:.75rem">' + escapeHtml(a.nom_vendeur || '-') + '</td>' +
                '<td style="padding:.75rem">' + escapeHtml(a.nom_client || 'Anonyme') + '</td>' +
                '<td style="padding:.75rem"><strong>' + Number(a.total || 0).toFixed(2) + ' Fc</strong></td>' +
                '</tr>';
            }

            function majBoutons(hasMore) {
              var prev = document.getElementById('archives-prev');
              var next = document.getElementById('archives-next');
              var first = document.getElementById('archives-first');
              var page = document.getElementById('archives-page');
              if (prev) prev.disabled = etat.bornes.length <= 1;
              if (first) first.disabled = etat.bornes.length <= 1;
              if (next) next.disabled = !hasMore;
              if (page) page.textContent = 'Page ' + etat.pageCourante;
            }

            function chargerArchives(cursorDate, cursorId) {
              if (etat.chargement) return;
              etat.chargement = true;

              var url = urlArchives({ limit: PAGE_SIZE, cursor_date: cursorDate, cursor_id: cursorId });

              fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (json) {
                  var rows = json.data || json.rows || [];
                  var tbody = document.getElementById('archives-tbody');
                  if (tbody) {
                    tbody.innerHTML = rows.length
                      ? rows.map(rendreLigne).join('')
                      : '<tr><td colspan="5" style="text-align:center;padding:1rem">Aucune vente archivée</td></tr>';
                  }

                  etat.total = json.total || 0;

                  var range = document.getElementById('archives-range');
                  if (range) {
                    var d = etat.pageCourante > 1 ? (etat.pageCourante - 1) * PAGE_SIZE + 1 : 0;
                    range.textContent = etat.total > 0
                      ? d + '–' + (d + rows.length - 1) + ' sur ' + etat.total + ' ventes archivées'
                      : 'Aucune archive';
                  }

                  var pag = document.getElementById('archives-pagination');
                  if (pag) pag.style.display = rows.length ? 'flex' : 'none';

                  if (json.next) {
                    etat.bornes[etat.pageCourante] = json.next;
                  }

                  majBoutons(json.has_more !== false && rows.length >= PAGE_SIZE);
                  etat.chargement = false;
                })
                .catch(function (err) {
                  console.error(err);
                  etat.chargement = false;
                });
            }

            document.addEventListener('DOMContentLoaded', function () {
              var next = document.getElementById('archives-next');
              var prev = document.getElementById('archives-prev');
              var first = document.getElementById('archives-first');

              if (next) next.addEventListener('click', function () {
                var borne = etat.bornes[etat.pageCourante];
                if (!borne) return;
                etat.pageCourante++;
                chargerArchives(borne.date, borne.id);
              });

              if (prev) prev.addEventListener('click', function () {
                if (etat.bornes.length <= 1) return;
                etat.pageCourante--;
                if (etat.pageCourante <= 1) {
                  etat.bornes = [];
                  chargerArchives(null, null);
                } else {
                  var borne = etat.bornes[etat.pageCourante - 1];
                  chargerArchives(borne.date, borne.id);
                }
              });

              if (first) first.addEventListener('click', function () {
                etat.bornes = [];
                etat.pageCourante = 1;
                chargerArchives(null, null);
              });
            });

            window.loadArchives = function () {
              var btn = document.getElementById('btn-load-archives');
              btn.disabled = true;
              btn.textContent = 'Chargement...';
              etat.bornes = [];
              etat.pageCourante = 1;
              chargerArchives(null, null);
              document.getElementById('archives-container').style.display = 'block';
              document.getElementById('archives-empty').style.display = 'none';
              btn.disabled = false;
              btn.textContent = 'Charger les archives';
            };
          })();
        </script>
      <?php endif; ?>

      <!-- Sale Details Modal -->
      <div id="sale-details-modal" class="modal">
        <div class="modal-content receipt-modal">
          <div class="receipt-scrollable">
            <div id="sale-details-content">
              <!-- Contenu généré par JavaScript -->
            </div>
          </div>
          <div class="receipt-actions">
            <button class="btn btn-secondary" onclick="document.getElementById('sale-details-modal').classList.remove('active')">
              Annuler
            </button>
            <button class="btn btn-primary" id="print-sale-btn">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="6 9 6 2 18 2 18 9"></polyline>
                <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                <rect x="6" y="14" width="12" height="8"></rect>
              </svg>
              Imprimer
            </button>
          </div>
        </div>
      </div>
