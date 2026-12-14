<?php

/**
 * Page de suivi du programme de fidélité.
 *
 * Affiche :
 *   - les indicateurs du programme (clients, points en circulation, PASSIF) ;
 *   - la liste des comptes (solde, carte, dernier mouvement) ;
 *   - l'historique des mouvements d'un client (au clic sur une ligne).
 *
 * ⚠️ Le solde est GLOBAL (tous magasins) : le filtre `shop_id` ne porte que
 * sur la boutique du DERNIER mouvement.
 */
?>
<?php
/**
 * Styles propres a la page fidelite (tableaux denses, compteurs).
 *
 * ⚠️ `styles.css` et `recharges.css` sont partages : on n'y touche pas.
 * `.modal-body` / `.modal-footer` n'existent que dans `recharges.css`
 * (charge uniquement sur la page « Recharges ») : sur cette page, seul
 * `styles.css` est charge, d'ou ce fichier complementaire.
 */
?>
<link rel="stylesheet" href="/assets/css/fidelite.css?v=2.0.0">

<div id="page-fidelite" class="page <?= ($page ?? '') == 'fidelite' ? 'active' : '' ?>">
    <div class="page-header fid-page-head">
        <div>
            <div class="fid-page-title">
                <h2>Fidélité</h2>
                <span class="fid-status <?= ($params['actif'] ?? true) ? 'is-active' : 'is-off' ?>">
                    <?= ($params['actif'] ?? true) ? 'Programme actif' : 'Programme inactif' ?>
                </span>
            </div>
            <p class="fid-page-sub">
                Suivi du programme de points, du solde client et de la traçabilité des encaissements.
            </p>
        </div>
        <?php
        /*
         * ⚠️ Pas de condition ici : la page `/fidelite` est deja reservee aux
         *    administrateurs (controle dans `PageController::fidelite()`).
         *    Le bouton d'import n'est donc visible que par eux.
         */
        ?>
        <button class="btn btn-primary" onclick="ouvrirModalImportFidelite()" title="Importer des clients et leurs points de fidélité depuis un fichier Excel">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                <polyline points="17 8 12 3 7 8"></polyline>
                <line x1="12" y1="3" x2="12" y2="15"></line>
            </svg>
            Importer des clients
        </button>
    </div>

    <!-- ── Indicateurs ─────────────────────────────────────────────────── -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-icon blue">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                    <circle cx="9" cy="7" r="4"></circle>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                </svg>
            </div>
            <div class="stat-info">
                <span class="stat-label">Clients fidélité</span>
                <span class="stat-value"><?= (int)($stats['clients'] ?? 0) ?></span>
                <span class="stat-period">Comptes ouverts sur le programme</span>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon cyan">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"></circle>
                    <path d="M12 7v5l3 2"></path>
                </svg>
            </div>
            <div class="stat-info">
                <span class="stat-label">Points en circulation</span>
                <span class="stat-value"><?= number_format($stats['points_en_circulation'] ?? 0, 0, ',', ' ') ?></span>
                <span class="stat-period">Encours sur l'ensemble des clients</span>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon orange">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 2v20"></path>
                    <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
                </svg>
            </div>
            <div class="stat-info">
                <span class="stat-label">Passif fidélité</span>
                <span class="stat-value is-risk">
                    <?= number_format($stats['valeur_passif_fc'] ?? 0, 2, ',', ' ') ?> Fc
                </span>
                <span class="stat-period">Dette commerciale à provisionner</span>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon green">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline>
                    <polyline points="17 6 23 6 23 12"></polyline>
                </svg>
            </div>
            <div class="stat-info">
                <span class="stat-label">Gagnés / utilisés</span>
                <span class="stat-value">
                    <?= number_format($stats['points_gagnes'] ?? 0, 0, ',', ' ') ?>
                    <span class="fid-muted">/</span>
                    <?php
                    /*
                     * ⚠️ `points_utilises` est un cumul NET signé (cf.
                     *    `Fidelite::getStats()`) : il est NEGATIF. On affiche
                     *    la magnitude consommée, sinon la tuile afficherait
                     *    « 27 123 / -10 669 ».
                     */
                    ?>
                    <?= number_format(abs((int)($stats['points_utilises'] ?? 0)), 0, ',', ' ') ?>
                </span>
                <span class="stat-period">Points attribués / points consommés</span>
            </div>
        </div>
    </div>

    <!-- ── Rappel des paramètres ───────────────────────────────────────── -->
    <!-- <div class="fid-rules">
        <span class="fid-rules-icon" aria-hidden="true">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"></circle>
                <line x1="12" y1="16" x2="12" y2="12"></line>
                <line x1="12" y1="8" x2="12.01" y2="8"></line>
            </svg>
        </span>
        <div class="fid-rules-body">
            <div class="fid-rules-head">Règles en vigueur</div>
            <ul class="fid-rules-list">
                <li>1 point pour <b><?= number_format($params['seuil'] ?? 1000, 0, ',', ' ') ?> Fc</b> HT dépensés</li>
                <li>1 point vaut <b><?= number_format($params['valeur_point'] ?? 10, 2, ',', ' ') ?> Fc</b></li>
                <li>Plafond <b><?= number_format($params['plafond_pct'] ?? 10, 0, ',', ' ') ?> %</b> du HT par ticket</li>
                <?php if ((int)($params['expire_mois'] ?? 0) > 0): ?>
                    <li>Expiration <b><?= (int)$params['expire_mois'] ?> mois</b> après le dernier achat</li>
                <?php endif; ?>
            </ul>
            <div class="fid-rules-note">
                Le solde est global : les points gagnés dans un magasin sont utilisables dans tous les autres.
            </div>
        </div>
    </div> -->

    <!-- ── Onglets : Comptes / Tracabilite ──────────────────────────────── -->
    <div class="fid-tabs" role="tablist" aria-label="Vues du programme de fidélité">
        <button type="button" id="tab-fidelite-comptes" class="fid-tab is-active"
            role="tab" aria-selected="true" aria-controls="fidelite-onglet-comptes"
            onclick="afficherOngletFidelite('comptes')">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                <circle cx="9" cy="7" r="4"></circle>
                <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
            </svg>
            Comptes clients
        </button>
        <button type="button" id="tab-fidelite-tracabilite" class="fid-tab"
            role="tab" aria-selected="false" aria-controls="fidelite-onglet-tracabilite"
            onclick="afficherOngletFidelite('tracabilite')">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 3v5h5"></path>
                <path d="M21 21v-5h-5"></path>
                <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"></path>
                <path d="M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
            </svg>
            Traçabilité
        </button>
    </div>

    <!-- ── Onglet 1 : les comptes ───────────────────────────────────────── -->
    <div id="fidelite-onglet-comptes" role="tabpanel" aria-labelledby="tab-fidelite-comptes">
        <!-- ── Liste des comptes ───────────────────────────────────────────── -->
        <div class="fid-toolbar">
            <div class="fid-search">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="8"></circle>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <input type="search" id="fid-search-comptes" placeholder="Rechercher un client, un téléphone ou une carte..."
                    autocomplete="off" aria-label="Rechercher un compte de fidélité">
            </div>
            <span class="fid-toolbar-count" id="fid-comptes-count">
                <?= number_format((int)($total ?? 0), 0, ',', ' ') ?> compte(s)
            </span>
            <div class="fid-toolbar-spacer"></div>
            <?php if (!empty($shops)): ?>
                <div class="fid-field">
                    <label for="fid-shop-filter">Boutique</label>
                    <select id="fid-shop-filter" class="client-number-input" style="min-width:180px;">
                        <option value="">Toutes les boutiques</option>
                        <?php foreach ($shops as $shop): ?>
                            <option value="<?= (int)$shop['id'] ?>" <?= (int)($shopId ?? 0) === (int)$shop['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($shop['nom'] ?? '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </div>

        <div class="table-container">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Client</th>
                        <th>Téléphone</th>
                        <th class="num">Solde</th>
                        <th class="num">Valeur</th>
                        <th class="num">Gagné</th>
                        <th class="num">Utilisé</th>
                        <th>Dernier mouvement</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="fid-comptes-body">
                    <?php if (empty($comptes)): ?>
                        <tr>
                            <td colspan="8">
                                <div class="fid-empty">
                                    <span class="fid-empty-icon" aria-hidden="true">
                                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                            <polyline points="7 10 12 15 17 10"></polyline>
                                            <line x1="12" y1="15" x2="12" y2="3"></line>
                                        </svg>
                                    </span>
                                    <span class="fid-empty-title">Aucun compte de fidélité</span>
                                    <span class="fid-empty-text">
                                        Les points apparaissent automatiquement au premier achat d'un client identifié.
                                    </span>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($comptes as $compte): ?>
                            <tr data-fid-search="<?= htmlspecialchars(strtolower(trim(
                                                        ($compte['nom_client'] ?? '') . ' ' .
                                                            ($compte['numero'] ?? '') . ' ' .
                                                            ($compte['code_client'] ?? '') . ' ' .
                                                            ($compte['code_fidelite'] ?? '')
                                                    ))) ?>">
                                <td>
                                    <span class="fid-cell-name">
                                        <strong><?= htmlspecialchars($compte['nom_client'] ?? '') ?></strong>
                                        <span class="fid-cell-sub"><?= htmlspecialchars($compte['code_client'] ?? '') ?></span>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($compte['numero'] ?? '') ?></td>
                                <td class="num">
                                    <span class="fid-points">
                                        <?= number_format((int)$compte['solde_points'], 0, ',', ' ') ?>
                                        <span>pts</span>
                                    </span>
                                </td>
                                <td class="num"><?= number_format((int)$compte['solde_points'] * (float)($params['valeur_point'] ?? 10), 2, ',', ' ') ?> Fc</td>
                                <td class="num">
                                    <span class="fid-delta <?= (int)$compte['total_gagne'] >= 0 ? 'is-gain' : 'is-risk' ?>">
                                        <?= (int)$compte['total_gagne'] > 0 ? '+' : '' ?><?= number_format((int)$compte['total_gagne'], 0, ',', ' ') ?>
                                    </span>
                                </td>
                                <td class="num">
                                    <?php
                                    /*
                                 * ⚠️ `total_utilise` est un compteur NET signé :
                                 *    il descend (donc négatif) à chaque
                                 *    consommation de points. On affiche la
                                 *    MAGNITUDE consommée — comme le fait deja
                                 *    la vue « Traçabilité » (`-m.points`) —
                                 *    sinon la colonne « Utilisé » afficherait
                                 *    « -10 669 », soit un double négatif.
                                 *
                                 *    Le signe reste dans la donnée (cf.
                                 *    `Fidelite::getStats()`) : seule
                                 *    l'AFFICHAGE est normalise ici.
                                 */
                                    $utilise = abs((int) $compte['total_utilise']);
                                    ?>
                                    <span class="fid-delta <?= $utilise > 0 ? 'is-use' : '' ?>">
                                        <?= number_format($utilise, 0, ',', ' ') ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="fid-muted">
                                        <?= !empty($compte['dernier_mouvement'])
                                            ? htmlspecialchars(date('d/m/Y H:i', strtotime($compte['dernier_mouvement'])))
                                            : '—' ?>
                                    </span>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-ghost btn-small"
                                        onclick="voirMouvementsFidelite(<?= (int)$compte['client_id'] ?>, '<?= htmlspecialchars($compte['nom_client'] ?? '') ?>')">
                                        Historique
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="fid-pagination" id="fid-pagination-comptes">
            <div class="pagination-info">
                <?= number_format((int)($total ?? 0), 0, ',', ' ') ?> compte(s) au total
            </div>
            <div class="pagination-buttons">
                <a class="btn btn-small is-disabled" aria-disabled="true">Précédent</a>
                <span class="pagination-page">Page 1</span>
                <a class="btn btn-small is-disabled" aria-disabled="true">Suivant</a>
            </div>
        </div>
    </div><!-- /fidelite-onglet-comptes -->

    <!-- ── Onglet 2 : TRACABILITE ────────────────────────────────────────
         « Quel vendeur a encaisse quels points pour quel client ».

         ⚠️ Les filtres et les vues sont charges en AJAX depuis
            `/api/fidelite/tracabilite`. Le tableau de la modale
            « Historique » ci-dessous reste la vue par CLIENT ; celui-ci
            ajoute la colonne VENDEUR (le nom FIGE dans le mouvement).
         -->
    <div id="fidelite-onglet-tracabilite" role="tabpanel" aria-labelledby="tab-fidelite-tracabilite" hidden>

        <!-- Filtres -->
        <div class="fid-filters">
            <div class="fid-field">
                <label for="trac-vendeur">Vendeur</label>
                <select id="trac-vendeur" class="client-number-input">
                    <option value="">Tous les vendeurs</option>
                </select>
            </div>
            <div class="fid-field">
                <label for="trac-boutique">Boutique</label>
                <select id="trac-boutique" class="client-number-input">
                    <option value="">Toutes les boutiques</option>
                    <?php foreach (($shops ?? []) as $shop): ?>
                        <option value="<?= (int)$shop['id'] ?>"><?= htmlspecialchars($shop['nom'] ?? '') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fid-field">
                <label for="trac-du">Du</label>
                <input type="date" id="trac-du" class="client-number-input">
            </div>
            <div class="fid-field">
                <label for="trac-au">Au</label>
                <input type="date" id="trac-au" class="client-number-input">
            </div>
            <div class="fid-field">
                <label for="trac-type">Type</label>
                <select id="trac-type" class="client-number-input">
                    <option value="">Tous</option>
                    <option value="gain">Gain</option>
                    <option value="utilisation">Utilisation</option>
                    <option value="annulation_gain">Annulation (gain)</option>
                    <option value="annulation_utilisation">Annulation (utilisation)</option>
                </select>
            </div>
        </div>

        <!-- Vues + actions -->
        <div class="fid-actions">
            <div class="fid-segment" role="group" aria-label="Vue du rapport de traçabilité">
                <button type="button" id="trac-vue-chrono" class="fid-segment-btn is-active"
                    onclick="changerVueTracabilite('chronologique')" aria-pressed="true">Chronologique</button>
                <button type="button" id="trac-vue-vendeur" class="fid-segment-btn"
                    onclick="changerVueTracabilite('vendeur')" aria-pressed="false">Par vendeur</button>
                <button type="button" id="trac-vue-client" class="fid-segment-btn"
                    onclick="changerVueTracabilite('client')" aria-pressed="false">Par client</button>
            </div>

            <div class="fid-toolbar-spacer"></div>

            <button type="button" class="btn btn-ghost" onclick="chargerTracabilite()">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="23 4 23 10 17 10"></polyline>
                    <polyline points="1 20 1 14 7 14"></polyline>
                    <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
                </svg>
                Actualiser
            </button>
            <button type="button" class="btn btn-secondary" onclick="exporterTracabilite()">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                    <polyline points="7 10 12 15 17 10"></polyline>
                    <line x1="12" y1="15" x2="12" y2="3"></line>
                </svg>
                Export CSV
            </button>
        </div>

        <!-- Tableau -->
        <div class="table-container is-scroll">
            <table class="data-table">
                <thead id="trac-thead"></thead>
                <tbody id="trac-tbody">
                    <tr>
                        <td colspan="12">
                            <div class="fid-empty">
                                <span class="fid-empty-title">Chargement des mouvements…</span>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div id="trac-resume" class="fid-resume"></div>
    </div><!-- /fidelite-onglet-tracabilite -->

    <!-- ── Historique (chargé en AJAX) ──────────────────────────────────── -->
    <!--
    ⚠️ MÊME VOCABULAIRE QUE LE MODAL D'IMPORT (voir plus bas) :
       `.modal` = overlay, `.modal-content` = la boîte. `styles.css` définit
       `.modal { display:none }` et `.modal.active { display:flex }` : sans
       la classe `active`, la boîte restait à `display:none` (hauteur 0) et
       le modal était INVISIBLE.
    -->
    <div id="fidelite-mouvements-modal" class="modal" style="display:none;">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="fidelite-mouvements-title">Mouvements</h3>
                <button type="button" class="close-modal" onclick="fermerMouvementsFidelite()" aria-label="Fermer">&times;</button>
            </div>
            <div id="fidelite-mouvements-body-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th class="num">Points</th>
                            <th class="num">Solde après</th>
                            <th class="num">Valeur</th>
                            <th>Vendeur</th>
                            <th>Boutique</th>
                            <th>N° facture</th>
                            <th>Motif</th>
                        </tr>
                    </thead>
                    <tbody id="fidelite-mouvements-body">
                        <tr>
                            <td colspan="9" style="text-align:center; padding:1rem;">Chargement...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ── Import de clients + points de fidelite (Excel) ──────────────── -->
    <!--
    ⚠️ VOCABULAIRE DES MODALES DU PROJET (cf. `caisse.php`) :
       `<div class="modal">` = l'overlay (position fixed, flex centré) et
       `<div class="modal-content">` = la boîte blanche.
       `styles.css` définit `.modal { display: none }` et
       `.modal.active { display: flex }` : sans la classe `active`, le
       modal reste invisible (hauteur 0).
    -->
    <div id="fidelite-import-modal" class="modal" style="display:none;">
        <div class="modal-content">
            <div class="modal-header">
                <h3>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: middle; margin-right: 8px;">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="17 8 12 3 7 8"></polyline>
                        <line x1="12" y1="3" x2="12" y2="15"></line>
                    </svg>
                    Importer des clients et leurs points
                </h3>
                <button type="button" class="close-modal" onclick="fermerModalImportFidelite()" aria-label="Fermer">&times;</button>
            </div>

            <!--
            ⚠️ Pas de classe `.modal-body` / `.modal-footer` dans le HTML :
               ces classes ne sont definies que dans `recharges.css` (chargee
               uniquement sur la page « Recharges »). Sur `/fidelite`, seul
               `styles.css` est charge : il ne connait que `.modal`,
               `.modal-content`, `.modal-header` et `.modal-actions`.
               Les equivalents de la page fidelite sont definis dans
               `fidelite.css` (`#fidelite-import-modal .modal-body`).
            -->
            <div class="modal-body">

                <div id="fidelite-import-message" style="display:none; margin-bottom:1rem;"></div>

                <!-- ── Etape 1 : formulaire ───────────────────────────────── -->
                <div id="fidelite-import-etape-form">

                    <!-- Encadré de regles : le comportement critique de l'import. -->
                    <div class="fid-note">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"></circle>
                            <line x1="12" y1="16" x2="12" y2="12"></line>
                            <line x1="12" y1="8" x2="12.01" y2="8"></line>
                        </svg>
                        <div>
                            <strong>Le fichier fait foi.</strong> Si un client existe déjà (même téléphone), son solde de
                            fidélité est <strong>remplacé</strong> par celui du fichier. Le code de carte est
                            <strong>généré automatiquement</strong> par le système — aucune colonne carte dans le fichier.
                        </div>
                    </div>

                    <div style="display:flex; gap:1rem; align-items:flex-start; flex-wrap:wrap;">
                        <div class="form-group" style="flex:1 1 280px; min-width:0; margin-bottom:0;">
                            <label for="fidelite-import-fichier">Fichier Excel (.xlsx)</label>
                            <!--
                            ⚠️ Le champ `<input type="file">` natif affiche
                            « Choose file » (anglais) et sort du style du
                            projet. On le cache et on declenche le dialogue
                            systeme via un bouton maison (le CSS `::file-selector-button`
                            n'est pas fiable sur tous les navigateurs).
                            -->
                            <input type="file" id="fidelite-import-fichier" accept=".xlsx"
                                onchange="onFichierImportFideliteChoisi()"
                                style="position:absolute; width:1px; height:1px; opacity:0; overflow:hidden;">
                            <div class="fid-file">
                                <button type="button" class="btn btn-secondary btn-small" onclick="document.getElementById('fidelite-import-fichier').click()">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                        <polyline points="14 2 14 8 20 8"></polyline>
                                    </svg>
                                    Choisir un fichier
                                </button>
                                <small id="fidelite-import-fichier-info" class="fid-file-info"></small>
                            </div>
                        </div>
                        <div class="form-group" style="flex:1 1 220px; min-width:0; margin-bottom:0;">
                            <label for="fidelite-import-source">Magasin source <span style="font-weight:400; color:var(--muted);">(facultatif)</span></label>
                            <input type="text" id="fidelite-import-source" placeholder="ex. Magasin Centre">
                        </div>
                    </div>

                    <!-- Gabarit + colonnes attendues. -->
                    <div style="margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid var(--border);">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:1rem; flex-wrap:wrap; margin-bottom:0.75rem;">
                            <span style="font-size:0.875rem; font-weight:600; color:var(--foreground);">Modèle à remplir</span>
                            <button type="button" class="btn btn-ghost btn-small" onclick="telechargerGabaritImportFidelite()">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                    <polyline points="7 10 12 15 17 10"></polyline>
                                    <line x1="12" y1="15" x2="12" y2="3"></line>
                                </svg>
                                Télécharger le modèle
                            </button>
                        </div>
                        <div style="font-size:0.8rem; color:var(--muted); line-height:1.7;">
                            Colonnes attendues :
                            <div class="fid-cols">
                                <code class="is-required">telephone</code>
                                <code class="is-required">nom</code>
                                <code class="is-required">points</code>
                                <code>date_expiration</code>
                                <code>type_client</code>
                                <code>adresse</code>
                                <code>nif</code>
                                <code>email</code>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── Etape 2 : rapport ───────────────────────────────────── -->
                <div id="fidelite-import-etape-rapport" style="display:none;">
                    <div id="fidelite-import-rapport-resume" style="margin-bottom:1.25rem;"></div>

                    <div style="max-height:340px; overflow:auto; border:1px solid var(--border); border-radius:var(--radius);">
                        <table class="data-table">
                            <thead style="position:sticky; top:0; z-index:1;">
                                <tr>
                                    <th>Ligne</th>
                                    <th>Statut</th>
                                    <th>Nom</th>
                                    <th>Téléphone</th>
                                    <th class="num">Solde avant</th>
                                    <th class="num">Solde après</th>
                                    <th>Message</th>
                                </tr>
                            </thead>
                            <tbody id="fidelite-import-rapport-body"></tbody>
                        </table>
                    </div>
                </div>

            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="fermerModalImportFidelite()">Fermer</button>
                <button type="button" id="fidelite-import-analyser" class="btn btn-primary" onclick="analyserImportFidelite()">
                    Analyser le fichier
                </button>
                <button type="button" id="fidelite-import-importer" class="btn btn-primary" onclick="executerImportFidelite()" style="display:none;">
                    Lancer l'import
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    /**
     * TRACABILITE DES POINTS DE FIDELITE
     * -------------------------------
     * « Quel vendeur a encaisse quels points pour quel client ».
     *
     * ⚠️ Le filtre VENDEUR porte sur le nom FIGE dans le mouvement, pas sur
     *    l'identifiant de l'utilisateur : la trace reste juste meme apres la
     *    suppression d'un vendeur.
     */
    let tracVueCourante = 'chronologique';

    /**
     * Libellés et classes des types de mouvement.
     *
     * ⚠️ Les classes de couleur sont celles de `fidelite.css` (`.fid-badge`
     *    + variante) : le JS ne fabrique plus de couleurs en dur.
     */
    const TRAC_LIBELLES = {
        gain: ['Gain', 'is-gain'],
        utilisation: ['Utilisation', 'is-use'],
        annulation_gain: ['Annulation (gain)', 'is-risk'],
        annulation_utilisation: ['Annulation (utilisation)', 'is-risk'],
        expiration: ['Expiration', 'is-risk'],
        ajustement: ['Ajustement', 'is-neutral']
    };

    /**
     * Affiche un onglet de la page fidelite.
     */
    function afficherOngletFidelite(onglet) {
        const ongletComptes = document.getElementById('fidelite-onglet-comptes');
        const ongletTrac = document.getElementById('fidelite-onglet-tracabilite');
        const btnComptes = document.getElementById('tab-fidelite-comptes');
        const btnTrac = document.getElementById('tab-fidelite-tracabilite');

        if (!ongletComptes || !ongletTrac) return;

        const actif = onglet === 'tracabilite';

        ongletComptes.hidden = actif;
        ongletTrac.hidden = !actif;

        // L'onglet actif porte la classe `is-active` (l'ancien code ecrivait
        // des styles en ligne : impossible a surcharger proprement).
        if (btnComptes) {
            btnComptes.classList.toggle('is-active', !actif);
            btnComptes.setAttribute('aria-selected', actif ? 'false' : 'true');
        }
        if (btnTrac) {
            btnTrac.classList.toggle('is-active', actif);
            btnTrac.setAttribute('aria-selected', actif ? 'true' : 'false');
        }

        // La premiere ouverture charge les donnees (et la liste des vendeurs).
        if (actif) chargerTracabilite();
    }

    /**
     * Change la vue du rapport (chronologique / vendeur / client).
     */
    function changerVueTracabilite(vue) {
        tracVueCourante = vue;

        const boutons = {
            'chronologique': 'trac-vue-chrono',
            'vendeur': 'trac-vue-vendeur',
            'client': 'trac-vue-client'
        };

        Object.keys(boutons).forEach(function(cle) {
            const btn = document.getElementById(boutons[cle]);
            if (!btn) return;
            const actif = cle === vue;
            btn.classList.toggle('is-active', actif);
            btn.setAttribute('aria-pressed', actif ? 'true' : 'false');
        });

        chargerTracabilite();
    }

    /**
     * Construit la querystring des filtres courants.
     */
    function queryTracabilite() {
        const params = new URLSearchParams();
        params.set('vue', tracVueCourante);

        const vendeur = document.getElementById('trac-vendeur')?.value || '';
        const boutique = document.getElementById('trac-boutique')?.value || '';
        const du = document.getElementById('trac-du')?.value || '';
        const au = document.getElementById('trac-au')?.value || '';
        const type = document.getElementById('trac-type')?.value || '';

        if (vendeur) params.set('vendeur', vendeur);
        if (boutique) params.set('boutique', boutique);
        if (du) params.set('du', du);
        if (au) params.set('au', au);
        if (type) params.set('type', type);

        return params.toString();
    }

    /**
     * Charge le rapport de tracabilite et le rend.
     */
    async function chargerTracabilite() {
        const thead = document.getElementById('trac-thead');
        const tbody = document.getElementById('trac-tbody');
        const resume = document.getElementById('trac-resume');

        if (!thead || !tbody) return;

        tbody.innerHTML = '<tr><td colspan="12">' + squeletteTracabilite() + '</td></tr>';

        try {
            const res = await fetch(APP_URL + '/api/fidelite/tracabilite?' + queryTracabilite());
            const data = await res.json();

            if (!data.success) {
                tbody.innerHTML = '<tr><td colspan="12">' +
                    etatVideTracabilite('Chargement impossible', data.message || data.error || 'Erreur', true) +
                    '</td></tr>';
                return;
            }

            // La liste des vendeurs alimente le filtre (elle depend des autres
            // filtres : on ne remplace la liste que si elle est vide).
            const selVendeur = document.getElementById('trac-vendeur');
            if (selVendeur && (!selVendeur.options.length || selVendeur.options.length === 1)) {
                (data.vendeurs || []).forEach(function(v) {
                    const opt = document.createElement('option');
                    opt.value = v.vendeur_nom;
                    opt.textContent = v.vendeur_code ? v.vendeur_nom + ' (' + v.vendeur_code + ')' : v.vendeur_nom;
                    selVendeur.appendChild(opt);
                });
            }

            if (tracVueCourante === 'vendeur') {
                rendreTracabiliteParVendeur(thead, tbody, data.donnees || []);
            } else if (tracVueCourante === 'client') {
                rendreTracabiliteParClient(thead, tbody, data.donnees || []);
            } else {
                rendreTracabiliteChrono(thead, tbody, data.donnees || []);
            }

            if (resume) {
                const total = data.total || 0;
                resume.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
                    'stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<path d="M3 3v5h5"></path><path d="M21 21v-5h-5"></path>' +
                    '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"></path>' +
                    '<path d="M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>' +
                    '<span>' + total + ' mouvement(s) correspondant aux filtres.</span>';
            }
        } catch (e) {
            console.error('Erreur tracabilite fidelite:', e);
            tbody.innerHTML = '<tr><td colspan="12">' +
                etatVideTracabilite('Connexion interrompue', 'Impossible de joindre le serveur. Réessayez.', true) +
                '</td></tr>';
        }
    }

    /**
     * Squelettes de chargement (le tableau est déjà vide à ce stade).
     */
    function squeletteTracabilite() {
        let html = '<div class="fid-empty">';
        for (let i = 0; i < 5; i++) {
            html += '<span class="fid-skeleton" style="width:' + (70 - i * 6) + '%;"></span>';
        }
        return html + '</div>';
    }

    /**
     * Etat vide (aucun mouvement / erreur) : il dit ce qui s'est passe et
     * ce qu'on peut faire, il ne dit pas juste « vide ».
     */
    function etatVideTracabilite(titre, texte, erreur) {
        return '<div class="fid-empty">' +
            '<span class="fid-empty-icon" aria-hidden="true">' +
            '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
            'stroke-linecap="round" stroke-linejoin="round">' +
            (erreur ?
                '<circle cx="12" cy="12" r="9"></circle><line x1="12" y1="8" x2="12" y2="12"></line>' +
                '<line x1="12" y1="16" x2="12.01" y2="16"></line>' :
                '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>' +
                '<polyline points="14 2 14 8 20 8"></polyline>') +
            '</svg></span>' +
            '<span class="fid-empty-title">' + escHtml(titre) + '</span>' +
            '<span class="fid-empty-text">' + escHtml(texte) + '</span>' +
            '</div>';
    }

    /**
     * Formate un nombre de points a la francaise (separateur de milliers).
     *
     * ⚠️ `toLocaleString('fr-FR')` utilise l'espace INSEPARABLE ETROITE
     *    (U+202F) — un caractere que le shell et les fichiers sources
     *    maifoldes ne rendent pas. On le remplace par une espace normale
     *    (U+0020) pour que la largeur des colonnes reste stable.
     *
     * @param {number|string} n
     * @returns {string}
     */
    function fidNombre(n) {
        const v = parseInt(n, 10) || 0;
        return v.toLocaleString('fr-FR').replace(/[\u202F\u00A0]/g, ' ');
    }

    /**
     * Vue CHRONOLOGIQUE : le trio date / vendeur / client, ligne par ligne.
     */
    function rendreTracabiliteChrono(thead, tbody, lignes) {
        thead.innerHTML = '<tr>' +
            '<th>Date</th>' +
            '<th>Vendeur</th>' +
            '<th>Code</th>' +
            '<th>Client</th>' +
            '<th>Boutique</th>' +
            '<th>Type</th>' +
            '<th class="num">Points</th>' +
            '<th class="num">Valeur</th>' +
            '<th>N° facture</th>' +
            '<th>Motif</th>' +
            '</tr>';

        if (!lignes.length) {
            tbody.innerHTML = '<tr><td colspan="10">' +
                etatVideTracabilite('Aucun mouvement', 'Aucun point n\'a été enregistré sur cette période.') +
                '</td></tr>';
            return;
        }

        tbody.innerHTML = lignes.map(function(m) {
            const lib = TRAC_LIBELLES[m.type] || [m.type, 'is-neutral'];
            const points = parseInt(m.points, 10) || 0;
            const signe = points > 0 ? '+' : '';
            const classe = points > 0 ? 'is-gain' : (points < 0 ? 'is-use' : 'is-neutral');
            return '<tr>' +
                '<td class="fid-muted" style="white-space:nowrap;">' + escHtml(new Date(m.created_at).toLocaleString('fr-FR')) + '</td>' +
                '<td style="font-weight:600;">' + escHtml(m.vendeur_nom || '—') + '</td>' +
                '<td class="fid-muted">' + escHtml(m.vendeur_code || '—') + '</td>' +
                '<td>' + escHtml(m.nom_client || '—') + (m.client_numero ? '<div class="fid-cell-sub">' + escHtml(m.client_numero) + '</div>' : '') + '</td>' +
                '<td class="fid-muted">' + escHtml(m.shop_nom || '—') + '</td>' +
                '<td><span class="fid-badge ' + lib[1] + '">' + escHtml(lib[0]) + '</span></td>' +
                '<td class="num"><span class="fid-delta ' + classe + '">' + signe + fidNombre(points) + '</span></td>' +
                '<td class="num">' + Number(m.valeur_fc || 0).toFixed(2) + ' Fc</td>' +
                '<td class="fid-muted">' + escHtml(m.numero_facture || '—') + '</td>' +
                '<td class="fid-muted">' + escHtml(m.motif || '') + '</td>' +
                '</tr>';
        }).join('');
    }

    /**
     * Vue PAR VENDEUR : la performance de chaque vendeur.
     */
    function rendreTracabiliteParVendeur(thead, tbody, lignes) {
        thead.innerHTML = '<tr>' +
            '<th>Vendeur</th>' +
            '<th>Code</th>' +
            '<th class="num">Tickets</th>' +
            '<th class="num">Clients</th>' +
            '<th class="num">Points gagnés</th>' +
            '<th class="num">Points utilisés</th>' +
            '<th class="num">Solde net</th>' +
            '<th class="num">Valeur gagnée</th>' +
            '<th class="num">Valeur utilisée</th>' +
            '<th>Dernier mouvement</th>' +
            '</tr>';

        if (!lignes.length) {
            tbody.innerHTML = '<tr><td colspan="10">' +
                etatVideTracabilite('Aucun mouvement', 'Aucun point n\'a été enregistré sur cette période.') +
                '</td></tr>';
            return;
        }

        tbody.innerHTML = lignes.map(function(v) {
            const nets = parseInt(v.points_nets, 10) || 0;
            const utilises = parseInt(v.points_utilises, 10) || 0;
            return '<tr>' +
                '<td style="font-weight:600;">' + escHtml(v.vendeur_nom || '—') + '</td>' +
                '<td class="fid-muted">' + escHtml(v.vendeur_code || '—') + '</td>' +
                '<td class="num">' + fidNombre(v.nb_tickets) + '</td>' +
                '<td class="num">' + fidNombre(v.nb_clients) + '</td>' +
                '<td class="num"><span class="fid-delta is-gain">+' + fidNombre(v.points_gagnes) + '</span></td>' +
                '<td class="num"><span class="fid-delta is-use">' + (utilises > 0 ? '−' : '') + fidNombre(utilises) + '</span></td>' +
                '<td class="num"><span class="fid-delta ' + (nets > 0 ? 'is-gain' : (nets < 0 ? 'is-use' : 'is-neutral')) + '">' +
                (nets > 0 ? '+' : '') + fidNombre(nets) + '</span></td>' +
                '<td class="num">' + Number(v.valeur_gagnee_fc || 0).toFixed(2) + ' Fc</td>' +
                '<td class="num">' + Number(v.valeur_utilisee_fc || 0).toFixed(2) + ' Fc</td>' +
                '<td class="fid-muted">' + (v.dernier_mouvement ? escHtml(new Date(v.dernier_mouvement).toLocaleString('fr-FR')) : '—') + '</td>' +
                '</tr>';
        }).join('');
    }

    /**
     * Vue PAR CLIENT : qui a fait quoi, pour quel client.
     */
    function rendreTracabiliteParClient(thead, tbody, lignes) {
        thead.innerHTML = '<tr>' +
            '<th>Client</th>' +
            '<th>Téléphone</th>' +
            '<th class="num">Vendeurs</th>' +
            '<th>Boutiques</th>' +
            '<th class="num">Points gagnés</th>' +
            '<th class="num">Points utilisés</th>' +
            '<th class="num">Solde net</th>' +
            '<th>Dernier mouvement</th>' +
            '</tr>';

        if (!lignes.length) {
            tbody.innerHTML = '<tr><td colspan="8">' +
                etatVideTracabilite('Aucun mouvement', 'Aucun point n\'a été enregistré sur cette période.') +
                '</td></tr>';
            return;
        }

        tbody.innerHTML = lignes.map(function(c) {
            const nets = parseInt(c.points_nets, 10) || 0;
            const utilises = parseInt(c.points_utilises, 10) || 0;
            return '<tr>' +
                '<td><strong>' + escHtml(c.nom_client || '—') + '</strong></td>' +
                '<td class="fid-muted">' + escHtml(c.client_numero || '—') + '</td>' +
                '<td class="num">' + fidNombre(c.nb_vendeurs) + '</td>' +
                '<td class="fid-muted">' + escHtml(c.boutiques || '—') + '</td>' +
                '<td class="num"><span class="fid-delta is-gain">+' + fidNombre(c.points_gagnes) + '</span></td>' +
                '<td class="num"><span class="fid-delta is-use">' + (utilises > 0 ? '−' : '') + fidNombre(utilises) + '</span></td>' +
                '<td class="num"><span class="fid-delta ' + (nets > 0 ? 'is-gain' : (nets < 0 ? 'is-use' : 'is-neutral')) + '">' +
                (nets > 0 ? '+' : '') + fidNombre(nets) + '</span></td>' +
                '<td class="fid-muted">' + (c.dernier_mouvement ? escHtml(new Date(c.dernier_mouvement).toLocaleString('fr-FR')) : '—') + '</td>' +
                '</tr>';
        }).join('');
    }

    /**
     * Export CSV : les MEMES filtres que l'ecran.
     */
    function exporterTracabilite() {
        window.location.href = APP_URL + '/api/fidelite/tracabilite/export?' + queryTracabilite();
    }

    /**
     * Historique des mouvements de fidélité d'un client.
     */
    async function voirMouvementsFidelite(clientId, nomClient) {
        const modal = document.getElementById('fidelite-mouvements-modal');
        const body = document.getElementById('fidelite-mouvements-body');
        const title = document.getElementById('fidelite-mouvements-title');

        if (!modal || !body) return;

        title.textContent = 'Mouvements — ' + nomClient;
        body.innerHTML = '<tr><td colspan="9"><div class="fid-empty"><span class="fid-empty-title">Chargement…</span></div></td></tr>';
        modal.classList.add('active');
        modal.style.display = 'flex';

        try {
            const res = await fetch(APP_URL + '/api/fidelite/client/' + clientId + '/mouvements?limit=200');
            const data = await res.json();

            if (!data.success || !data.mouvements || data.mouvements.length === 0) {
                body.innerHTML = '<tr><td colspan="9">' +
                    etatVideTracabilite('Aucun mouvement', 'Ce client n\'a encore aucun mouvement de fidélité.') +
                    '</td></tr>';
                return;
            }

            body.innerHTML = data.mouvements.map(m => {
                const lib = TRAC_LIBELLES[m.type] || [m.type, 'is-neutral'];
                const points = parseInt(m.points, 10) || 0;
                const signe = points > 0 ? '+' : '';
                const classe = points > 0 ? 'is-gain' : (points < 0 ? 'is-use' : 'is-neutral');
                return '<tr>' +
                    '<td class="fid-muted" style="white-space:nowrap;">' + escHtml(new Date(m.created_at).toLocaleString('fr-FR')) + '</td>' +
                    '<td><span class="fid-badge ' + lib[1] + '">' + escHtml(lib[0]) + '</span></td>' +
                    '<td class="num"><span class="fid-delta ' + classe + '">' + signe + fidNombre(points) + '</span></td>' +
                    '<td class="num">' + fidNombre(m.solde_apres) + '</td>' +
                    '<td class="num">' + Number(m.valeur_fc || 0).toFixed(2) + ' Fc</td>'
                    // ⚠️ Le VENDEUR est la trace demandee : c'est le nom FIGE dans
                    //    le mouvement (il survit a la suppression du vendeur).
                    +
                    '<td style="font-weight:600;">' + escHtml(m.vendeur_nom || '—') + '</td>' +
                    '<td class="fid-muted">' + escHtml(m.shop_nom || '—') + '</td>' +
                    '<td class="fid-muted">' + escHtml(m.numero_facture || '—') + '</td>' +
                    '<td class="fid-muted">' + escHtml(m.motif || '') + '</td>' +
                    '</tr>';
            }).join('');
        } catch (e) {
            body.innerHTML = '<tr><td colspan="9">' +
                etatVideTracabilite('Chargement impossible', 'Impossible de récupérer les mouvements.', true) +
                '</td></tr>';
        }
    }

    function fermerMouvementsFidelite() {
        const modal = document.getElementById('fidelite-mouvements-modal');
        if (!modal) return;
        modal.classList.remove('active');
        modal.style.display = 'none';
    }

    /**
     * Filtre de recherche sur la liste des comptes.
     *
     * ⚠️ Filtre purely VISUEL : il joue sur les lignes DÉJÀ rendues par le
     *    serveur (le serveur impose sa limite et son offset). Le compteur
     *    affiche le nombre de lignes visibles, pas le nombre de comptes en
     *    base.
     */
    function filtrerComptesFidelite() {
        const input = document.getElementById('fid-search-comptes');
        const tbody = document.getElementById('fid-comptes-body');
        const compteur = document.getElementById('fid-comptes-count');

        if (!input || !tbody) return;

        const terme = input.value.trim().toLowerCase();
        const lignes = Array.prototype.slice.call(tbody.querySelectorAll('tr[data-fid-search]'));

        let visibles = 0;
        lignes.forEach(function(ligne) {
            const haystack = ligne.getAttribute('data-fid-search') || '';
            const match = !terme || haystack.indexOf(terme) !== -1;
            ligne.style.display = match ? '' : 'none';
            if (match) visibles++;
        });

        // Le message « aucun compte » ne doit pas réapparaitre quand on filtre.
        const vide = tbody.querySelector('tr:not([data-fid-search])');
        if (vide) vide.style.display = (terme && visibles === 0) ? '' : 'none';

        if (compteur) {
            compteur.textContent = terme ?
                visibles + ' / ' + lignes.length + ' compte(s)' :
                lignes.length + ' compte(s) affichés';
        }
    }

    function escHtml(s) {
        const div = document.createElement('div');
        div.textContent = s == null ? '' : String(s);
        return div.innerHTML;
    }

    // ── Branchement des contrôles de la page ────────────────────────────

    /**
     * Applique la variante CLAIR ou SOMBRE des jetons de la page.
     *
     * ⚠️ `prefers-color-scheme` ne suffit PAS : le POS a 12 THEMES manuels
     *    (cf. `theme.js`), dont un seul est sombre (`black`). Le thème
     *    sombre est choisi par l'utilisateur, indépendamment de l'OS.
     *
     *    On lit donc le thème réellement appliqué (les variables CSS que
     *    `applyTheme()` pose sur `<html>`) et on bascule une classe.
     */
    function fidAppliquerTheme() {
        const page = document.getElementById('page-fidelite');
        if (!page) return;

        const styles = getComputedStyle(document.documentElement);
        const card = (styles.getPropertyValue('--card') || '').trim().toLowerCase();

        // On compare la LUMINANCE de la carte : un fond sombre (theme
        // `black` : #1E293B) declenche la variante sombre. C'est plus robuste
        // qu'une liste de noms de themes (qui evolue).
        const rgb = card.match(/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/);
        let sombre = false;

        if (rgb) {
            const [r, g, b] = [1, 2, 3].map(i => parseInt(rgb[i], 16));
            const lum = 0.2126 * r + 0.7152 * g + 0.0722 * b;
            sombre = lum < 128;
        }

        page.classList.toggle('is-dark', sombre);
    }

    document.addEventListener('DOMContentLoaded', function() {
        fidAppliquerTheme();

        // `theme.js` pose les variables CSS sur `<html>` a chaque changement
        // de theme. On observe l'attribut `style` : c'est plus fiable qu'un
        // monkey-patch de `applyTheme` (le theme peut etre applique avant
        // que cette page ne soit montee, ou depuis le cache local).
        if (window.MutationObserver) {
            const observer = new MutationObserver(function() {
                fidAppliquerTheme();
            });
            observer.observe(document.documentElement, {
                attributes: true,
                attributeFilter: ['style'],
            });
        }

        const recherche = document.getElementById('fid-search-comptes');
        if (recherche) {
            recherche.addEventListener('input', filtrerComptesFidelite);
        }

        // Le filtre boutique (super_admin) recharge la page : la liste des
        // comptes est rendue par le serveur.
        const filtreBoutique = document.getElementById('fid-shop-filter');
        if (filtreBoutique) {
            filtreBoutique.addEventListener('change', function() {
                const url = new URL(window.location.href);
                if (this.value) {
                    url.searchParams.set('shop_id', this.value);
                } else {
                    url.searchParams.delete('shop_id');
                }
                window.location.href = url.toString();
            });
        }
    });
</script>