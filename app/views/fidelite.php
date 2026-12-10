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
<link rel="stylesheet" href="/assets/css/fidelite.css?v=1.0.2">

<div id="page-fidelite" class="page <?= ($page ?? '') == 'fidelite' ? 'active' : '' ?>">
    <div class="page-header">
        <h2>Fidélité</h2>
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
    <div class="stats-grid" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px,1fr)); gap:1rem; margin-bottom:1.5rem;">
        <div class="stat-card" style="background:#fff; border:1px solid var(--border); border-radius:12px; padding:1rem;">
            <div style="font-size:0.75rem; color:#64748b; text-transform:uppercase; letter-spacing:0.03em;">Clients fidélité</div>
            <div style="font-size:1.6rem; font-weight:700; margin-top:4px;"><?= (int)($stats['clients'] ?? 0) ?></div>
        </div>
        <div class="stat-card" style="background:#fff; border:1px solid var(--border); border-radius:12px; padding:1rem;">
            <div style="font-size:0.75rem; color:#64748b; text-transform:uppercase; letter-spacing:0.03em;">Points en circulation</div>
            <div style="font-size:1.6rem; font-weight:700; margin-top:4px;"><?= number_format($stats['points_en_circulation'] ?? 0, 0, ',', ' ') ?></div>
        </div>
        <div class="stat-card" style="background:#fff; border:1px solid #fcd34d; border-radius:12px; padding:1rem;">
            <div style="font-size:0.75rem; color:#92400e; text-transform:uppercase; letter-spacing:0.03em;">Passif fidélité</div>
            <div style="font-size:1.6rem; font-weight:700; margin-top:4px; color:#92400e;">
                <?= number_format($stats['valeur_passif_fc'] ?? 0, 2, ',', ' ') ?> Fc
            </div>
            <div style="font-size:0.7rem; color:#92400e; margin-top:4px;">Dette commerciale à provisionner</div>
        </div>
        <div class="stat-card" style="background:#fff; border:1px solid var(--border); border-radius:12px; padding:1rem;">
            <div style="font-size:0.75rem; color:#64748b; text-transform:uppercase; letter-spacing:0.03em;">Points gagnés / utilisés</div>
            <div style="font-size:1.2rem; font-weight:700; margin-top:4px;">
                <?= number_format($stats['points_gagnes'] ?? 0, 0, ',', ' ') ?>
                <span style="color:#94a3b8; font-weight:400;">/</span>
                <?= number_format($stats['points_utilises'] ?? 0, 0, ',', ' ') ?>
            </div>
        </div>
    </div>

    <!-- ── Rappel des paramètres ───────────────────────────────────────── -->
    <div style="background:#f8fafc; border:1px solid var(--border); border-radius:10px; padding:0.85rem 1rem; margin-bottom:1rem; font-size:0.85rem; color:#475569;">
        <strong>Règles en vigueur :</strong>
        1 point pour <?= number_format($params['seuil'] ?? 1000, 0, ',', ' ') ?> Fc HT dépensés ·
        1 point vaut <?= number_format($params['valeur_point'] ?? 10, 2, ',', ' ') ?> Fc ·
        plafond <?= number_format($params['plafond_pct'] ?? 10, 0, ',', ' ') ?> % du HT par ticket ·
        programme <?= ($params['actif'] ?? true) ? 'ACTIF' : 'INACTIF' ?>.
        <br>
        <span style="font-size:0.78rem; color:#64748b;">
            Le solde est global : les points gagnés dans un magasin sont utilisables dans tous les autres.
        </span>
    </div>

    <!-- ── Onglets : Comptes / Tracabilite ──────────────────────────────── -->
    <div style="display:flex; gap:0.5rem; margin-bottom:1rem; border-bottom:2px solid var(--border);">
        <button type="button" id="tab-fidelite-comptes" class="btn btn-secondary"
            onclick="afficherOngletFidelite('comptes')"
            style="border-bottom:none; border-radius:8px 8px 0 0; font-weight:700; background:var(--primary); color:#fff;">
            Comptes clients
        </button>
        <button type="button" id="tab-fidelite-tracabilite" class="btn btn-secondary"
            onclick="afficherOngletFidelite('tracabilite')"
            style="border-bottom:none; border-radius:8px 8px 0 0;">
            Tracabilite
        </button>
    </div>

    <!-- ── Onglet 1 : les comptes ───────────────────────────────────────── -->
    <div id="fidelite-onglet-comptes">
    <!-- ── Liste des comptes ───────────────────────────────────────────── -->
    <div class="table-container">
        <table class="data-table" style="width:100%; border-collapse:collapse;">
            <thead>
                <tr>
                    <th>Client</th>
                    <th>Téléphone</th>
                    <th>Carte</th>
                    <th>Solde</th>
                    <th>Valeur</th>
                    <th>Gagné</th>
                    <th>Utilisé</th>
                    <th>Dernier mouvement</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($comptes)): ?>
                    <tr>
                        <td colspan="9" style="text-align:center; padding:1rem; color:#64748b;">
                            Aucun compte de fidélité. Les points apparaissent automatiquement au premier achat d'un client identifié.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($comptes as $compte): ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($compte['nom_client'] ?? '') ?></strong>
                                <div style="font-size:0.75rem; color:#94a3b8;"><?= htmlspecialchars($compte['code_client'] ?? '') ?></div>
                            </td>
                            <td><?= htmlspecialchars($compte['numero'] ?? '') ?></td>
                            <td>
                                <?php if (!empty($compte['code_fidelite'])): ?>
                                    <code style="font-size:0.75rem;"><?= htmlspecialchars($compte['code_fidelite']) ?></code>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-size:0.75rem;">—</span>
                                <?php endif; ?>
                            </td>
                            <td><strong><?= number_format((int)$compte['solde_points'], 0, ',', ' ') ?></strong> pts</td>
                            <td><?= number_format((int)$compte['solde_points'] * (float)($params['valeur_point'] ?? 10), 2, ',', ' ') ?> Fc</td>
                            <td style="color:#166534;"><?= number_format((int)$compte['total_gagne'], 0, ',', ' ') ?></td>
                            <td style="color:#b45309;"><?= number_format((int)$compte['total_utilise'], 0, ',', ' ') ?></td>
                            <td style="font-size:0.8rem; color:#64748b;">
                                <?= !empty($compte['dernier_mouvement'])
                                    ? htmlspecialchars(date('d/m/Y H:i', strtotime($compte['dernier_mouvement'])))
                                    : '—' ?>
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
    </div><!-- /fidelite-onglet-comptes -->

    <!-- ── Onglet 2 : TRACABILITE ────────────────────────────────────────
         « Quel vendeur a encaisse quels points pour quel client ».

         ⚠️ Les filtres et les vues sont charges en AJAX depuis
            `/api/fidelite/tracabilite`. Le tableau de la modale
            « Historique » ci-dessous reste la vue par CLIENT ; celui-ci
            ajoute la colonne VENDEUR (le nom FIGE dans le mouvement).
         -->
    <div id="fidelite-onglet-tracabilite" style="display:none;">

        <!-- Filtres -->
        <div style="background:var(--background); border:1px solid var(--border); border-radius:10px; padding:1rem; margin-bottom:1rem;">
            <div style="display:flex; gap:0.75rem; flex-wrap:wrap; align-items:flex-end;">
                <div style="flex:1; min-width:160px;">
                    <label style="font-size:.75rem; font-weight:600; display:block; margin-bottom:.25rem;">Vendeur</label>
                    <select id="trac-vendeur" class="client-number-input" style="width:100%;">
                        <option value="">Tous les vendeurs</option>
                    </select>
                </div>
                <div style="flex:1; min-width:150px;">
                    <label style="font-size:.75rem; font-weight:600; display:block; margin-bottom:.25rem;">Boutique</label>
                    <select id="trac-boutique" class="client-number-input" style="width:100%;">
                        <option value="">Toutes les boutiques</option>
                        <?php foreach (($shops ?? []) as $shop): ?>
                            <option value="<?= (int)$shop['id'] ?>"><?= htmlspecialchars($shop['nom'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="flex:1; min-width:140px;">
                    <label style="font-size:.75rem; font-weight:600; display:block; margin-bottom:.25rem;">Du</label>
                    <input type="date" id="trac-du" class="client-number-input" style="width:100%;">
                </div>
                <div style="flex:1; min-width:140px;">
                    <label style="font-size:.75rem; font-weight:600; display:block; margin-bottom:.25rem;">Au</label>
                    <input type="date" id="trac-au" class="client-number-input" style="width:100%;">
                </div>
                <div style="flex:1; min-width:150px;">
                    <label style="font-size:.75rem; font-weight:600; display:block; margin-bottom:.25rem;">Type</label>
                    <select id="trac-type" class="client-number-input" style="width:100%;">
                        <option value="">Tous</option>
                        <option value="gain">Gain</option>
                        <option value="utilisation">Utilisation</option>
                        <option value="annulation_gain">Annulation (gain)</option>
                        <option value="annulation_utilisation">Annulation (utilisation)</option>
                    </select>
                </div>
            </div>

            <!-- Vues + actions -->
            <div style="display:flex; gap:0.5rem; margin-top:0.85rem; flex-wrap:wrap; align-items:center;">
                <button type="button" id="trac-vue-chrono" class="btn btn-secondary" onclick="changerVueTracabilite('chronologique')"
                    style="font-weight:700; background:var(--primary); color:#fff;">Chronologique</button>
                <button type="button" id="trac-vue-vendeur" class="btn btn-secondary" onclick="changerVueTracabilite('vendeur')">Par vendeur</button>
                <button type="button" id="trac-vue-client" class="btn btn-secondary" onclick="changerVueTracabilite('client')">Par client</button>

                <div style="flex:1;"></div>

                <button type="button" class="btn btn-ghost" onclick="chargerTracabilite()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle; margin-right:6px;">
                        <polyline points="23 4 23 10 17 10"></polyline>
                        <polyline points="1 20 1 14 7 14"></polyline>
                        <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
                    </svg>
                    Actualiser
                </button>
                <button type="button" class="btn btn-secondary" onclick="exporterTracabilite()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle; margin-right:6px;">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="7 10 12 15 17 10"></polyline>
                        <line x1="12" y1="15" x2="12" y2="3"></line>
                    </svg>
                    Export CSV
                </button>
            </div>
        </div>

        <!-- Tableau -->
        <div class="table-container">
            <table class="data-table" style="width:100%; border-collapse:collapse;">
                <thead id="trac-thead"></thead>
                <tbody id="trac-tbody">
                    <tr><td colspan="12" style="text-align:center; padding:2rem; color:var(--muted);">Chargement...</td></tr>
                </tbody>
            </table>
        </div>
        <div id="trac-resume" style="margin-top:0.75rem; font-size:0.8rem; color:var(--muted);"></div>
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
        <div class="modal-content" style="max-width: 1000px; max-height: 82vh; overflow: auto; padding: 0;">
            <div class="modal-header">
                <h3 id="fidelite-mouvements-title">Mouvements</h3>
                <button class="close-modal" onclick="fermerMouvementsFidelite()">&times;</button>
            </div>
            <div style="padding: 1.25rem;">
                <table class="data-table" style="width:100%; border-collapse:collapse; font-size:0.8rem;">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Points</th>
                            <th>Solde après</th>
                            <th>Valeur</th>
                            <th>Vendeur</th>
                            <th>Boutique</th>
                            <th>N° facture</th>
                            <th>Motif</th>
                        </tr>
                    </thead>
                    <tbody id="fidelite-mouvements-body">
                        <tr><td colspan="9" style="text-align:center; padding:1rem;">Chargement...</td></tr>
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
        <div class="modal-content" style="max-width: 860px; padding: 0;">
            <div class="modal-header">
                <h3>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: middle; margin-right: 8px;">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="17 8 12 3 7 8"></polyline>
                        <line x1="12" y1="3" x2="12" y2="15"></line>
                    </svg>
                    Importer des clients et leurs points
                </h3>
                <button class="close-modal" onclick="fermerModalImportFidelite()">&times;</button>
            </div>

            <!--
            ⚠️ Pas de classe `.modal-body` / `.modal-footer` ici : ces classes
               ne sont definies que dans `recharges.css` (chargee uniquement
               sur la page « Recharges »). Sur `/fidelite`, seul `styles.css`
               est charge : il ne connaît que `.modal`, `.modal-content`,
               `.modal-header` et `.modal-actions`.
            -->
            <div style="padding: 1.5rem;">

                <div id="fidelite-import-message" style="display:none; margin-bottom:1rem;"></div>

                <!-- ── Etape 1 : formulaire ───────────────────────────────── -->
                <div id="fidelite-import-etape-form">

                    <!-- Encadré de regles : le comportement critique de l'import. -->
                    <div style="background:#f0f9ff; border:1px solid #bae6fd; border-left:3px solid var(--primary); border-radius:var(--radius); padding:0.9rem 1rem; margin-bottom:1.5rem; font-size:0.85rem; line-height:1.6; color:#075985;">
                        <strong>Le fichier fait foi.</strong> Si un client existe déjà (même téléphone), son solde de
                        fidélité est <strong>remplacé</strong> par celui du fichier. Le code de carte est
                        <strong>généré automatiquement</strong> par le système — aucune colonne carte dans le fichier.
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
                            <div style="display:flex; align-items:center; gap:0.6rem;">
                                <button type="button" class="btn btn-secondary btn-small" onclick="document.getElementById('fidelite-import-fichier').click()">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                        <polyline points="14 2 14 8 20 8"></polyline>
                                    </svg>
                                    Choisir un fichier
                                </button>
                                <small id="fidelite-import-fichier-info" style="color:var(--muted);"></small>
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
                            Colonnes attendues : <code>telephone</code> (obligatoire), <code>nom</code> (obligatoire),
                            <code>points</code> (obligatoire), puis facultativement
                            <code>date_expiration</code>, <code>type_client</code>, <code>adresse</code>,
                            <code>nif</code>, <code>email</code>.
                        </div>
                    </div>
                </div>

                <!-- ── Etape 2 : rapport ───────────────────────────────────── -->
                <div id="fidelite-import-etape-rapport" style="display:none;">
                    <div id="fidelite-import-rapport-resume" style="margin-bottom:1.25rem;"></div>

                    <div style="max-height:340px; overflow:auto; border:1px solid var(--border); border-radius:var(--radius);">
                        <table class="data-table" style="width:100%; border-collapse:collapse; font-size:0.82rem;">
                            <thead style="position:sticky; top:0; z-index:1;">
                                <tr>
                                    <th>Ligne</th>
                                    <th>Statut</th>
                                    <th>Nom</th>
                                    <th>Téléphone</th>
                                    <th style="text-align:right;">Solde avant</th>
                                    <th style="text-align:right;">Solde après</th>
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
 * Affiche un onglet de la page fidelite.
 */
function afficherOngletFidelite(onglet) {
    const ongletComptes = document.getElementById('fidelite-onglet-comptes');
    const ongletTrac = document.getElementById('fidelite-onglet-tracabilite');
    const btnComptes = document.getElementById('tab-fidelite-comptes');
    const btnTrac = document.getElementById('tab-fidelite-tracabilite');

    if (!ongletComptes || !ongletTrac) return;

    const actif = onglet === 'tracabilite';
    ongletComptes.style.display = actif ? 'none' : 'block';
    ongletTrac.style.display = actif ? 'block' : 'none';

    const styleActif = 'border-bottom:none; border-radius:8px 8px 0 0; font-weight:700; background:var(--primary); color:#fff;';
    const styleInactif = 'border-bottom:none; border-radius:8px 8px 0 0;';

    if (btnComptes) btnComptes.setAttribute('style', actif ? styleInactif : styleActif);
    if (btnTrac) btnTrac.setAttribute('style', actif ? styleActif : styleInactif);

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

    Object.keys(boutons).forEach(function (cle) {
        const btn = document.getElementById(boutons[cle]);
        if (!btn) return;
        btn.setAttribute('style', cle === vue
            ? 'font-weight:700; background:var(--primary); color:#fff;'
            : '');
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

const TRAC_LIBELLES = {
    gain: ['Gain', '#166534'],
    utilisation: ['Utilisation', '#b45309'],
    annulation_gain: ['Annulation (gain)', '#dc2626'],
    annulation_utilisation: ['Annulation (utilisation)', '#dc2626'],
    expiration: ['Expiration', '#dc2626'],
    ajustement: ['Ajustement', '#64748b']
};

/**
 * Charge le rapport de tracabilite et le rend.
 */
async function chargerTracabilite() {
    const thead = document.getElementById('trac-thead');
    const tbody = document.getElementById('trac-tbody');
    const resume = document.getElementById('trac-resume');

    if (!thead || !tbody) return;

    tbody.innerHTML = '<tr><td colspan="12" style="text-align:center; padding:2rem; color:var(--muted);">Chargement...</td></tr>';

    try {
        const res = await fetch(APP_URL + '/api/fidelite/tracabilite?' + queryTracabilite());
        const data = await res.json();

        if (!data.success) {
            tbody.innerHTML = '<tr><td colspan="12" style="text-align:center; padding:2rem; color:#dc2626;">'
                + escHtml(data.message || data.error || 'Erreur') + '</td></tr>';
            return;
        }

        // La liste des vendeurs alimente le filtre (elle depend des autres
        // filtres : on ne remplace la liste que si elle est vide).
        const selVendeur = document.getElementById('trac-vendeur');
        if (selVendeur && (!selVendeur.options.length || selVendeur.options.length === 1)) {
            (data.vendeurs || []).forEach(function (v) {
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
            resume.textContent = data.total + ' mouvement(s) correspondant aux filtres.';
        }
    } catch (e) {
        console.error('Erreur tracabilite fidelite:', e);
        tbody.innerHTML = '<tr><td colspan="12" style="text-align:center; padding:2rem; color:#dc2626;">Erreur réseau</td></tr>';
    }
}

/**
 * Vue CHRONOLOGIQUE : le trio date / vendeur / client, ligne par ligne.
 */
function rendreTracabiliteChrono(thead, tbody, lignes) {
    thead.innerHTML = '<tr>'
        + '<th>Date</th>'
        + '<th>Vendeur</th>'
        + '<th>Code</th>'
        + '<th>Client</th>'
        + '<th>Boutique</th>'
        + '<th>Type</th>'
        + '<th>Points</th>'
        + '<th>Valeur</th>'
        + '<th>N° facture</th>'
        + '<th>Motif</th>'
        + '</tr>';

    if (!lignes.length) {
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:2rem; color:var(--muted);">Aucun mouvement.</td></tr>';
        return;
    }

    tbody.innerHTML = lignes.map(function (m) {
        const lib = TRAC_LIBELLES[m.type] || [m.type, '#64748b'];
        const points = parseInt(m.points, 10) || 0;
        const signe = points > 0 ? '+' : '';
        return '<tr>'
            + '<td style="font-size:0.8rem; white-space:nowrap;">' + escHtml(new Date(m.created_at).toLocaleString('fr-FR')) + '</td>'
            + '<td style="font-weight:600;">' + escHtml(m.vendeur_nom || '—') + '</td>'
            + '<td style="font-size:0.75rem; color:#64748b;">' + escHtml(m.vendeur_code || '—') + '</td>'
            + '<td>' + escHtml(m.nom_client || '—') + (m.client_numero ? '<div style="font-size:0.72rem; color:#94a3b8;">' + escHtml(m.client_numero) + '</div>' : '') + '</td>'
            + '<td style="font-size:0.8rem;">' + escHtml(m.shop_nom || '—') + '</td>'
            + '<td style="color:' + lib[1] + '; font-size:0.8rem;">' + escHtml(lib[0]) + '</td>'
            + '<td style="color:' + lib[1] + '; font-weight:700;">' + signe + points + '</td>'
            + '<td>' + Number(m.valeur_fc || 0).toFixed(2) + ' Fc</td>'
            + '<td style="font-size:0.78rem;">' + escHtml(m.numero_facture || '—') + '</td>'
            + '<td style="font-size:0.78rem; color:#64748b;">' + escHtml(m.motif || '') + '</td>'
            + '</tr>';
    }).join('');
}

/**
 * Vue PAR VENDEUR : la performance de chaque vendeur.
 */
function rendreTracabiliteParVendeur(thead, tbody, lignes) {
    thead.innerHTML = '<tr>'
        + '<th>Vendeur</th>'
        + '<th>Code</th>'
        + '<th>Tickets</th>'
        + '<th>Clients</th>'
        + '<th>Points gagnés</th>'
        + '<th>Points utilisés</th>'
        + '<th>Solde net</th>'
        + '<th>Valeur gagnée</th>'
        + '<th>Valeur utilisée</th>'
        + '<th>Dernier mouvement</th>'
        + '</tr>';

    if (!lignes.length) {
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:2rem; color:var(--muted);">Aucun mouvement.</td></tr>';
        return;
    }

    tbody.innerHTML = lignes.map(function (v) {
        const nets = parseInt(v.points_nets, 10) || 0;
        return '<tr>'
            + '<td style="font-weight:600;">' + escHtml(v.vendeur_nom || '—') + '</td>'
            + '<td style="font-size:0.75rem; color:#64748b;">' + escHtml(v.vendeur_code || '—') + '</td>'
            + '<td>' + (parseInt(v.nb_tickets, 10) || 0) + '</td>'
            + '<td>' + (parseInt(v.nb_clients, 10) || 0) + '</td>'
            + '<td style="color:#166534; font-weight:600;">' + (parseInt(v.points_gagnes, 10) || 0) + '</td>'
            + '<td style="color:#b45309; font-weight:600;">' + (parseInt(v.points_utilises, 10) || 0) + '</td>'
            + '<td style="font-weight:700;">' + (nets > 0 ? '+' : '') + nets + '</td>'
            + '<td>' + Number(v.valeur_gagnee_fc || 0).toFixed(2) + ' Fc</td>'
            + '<td>' + Number(v.valeur_utilisee_fc || 0).toFixed(2) + ' Fc</td>'
            + '<td style="font-size:0.78rem; color:#64748b;">'
            + (v.dernier_mouvement ? escHtml(new Date(v.dernier_mouvement).toLocaleString('fr-FR')) : '—') + '</td>'
            + '</tr>';
    }).join('');
}

/**
 * Vue PAR CLIENT : qui a fait quoi, pour quel client.
 */
function rendreTracabiliteParClient(thead, tbody, lignes) {
    thead.innerHTML = '<tr>'
        + '<th>Client</th>'
        + '<th>Téléphone</th>'
        + '<th>Carte</th>'
        + '<th>Vendeurs</th>'
        + '<th>Boutiques</th>'
        + '<th>Points gagnés</th>'
        + '<th>Points utilisés</th>'
        + '<th>Solde net</th>'
        + '<th>Dernier mouvement</th>'
        + '</tr>';

    if (!lignes.length) {
        tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:2rem; color:var(--muted);">Aucun mouvement.</td></tr>';
        return;
    }

    tbody.innerHTML = lignes.map(function (c) {
        const nets = parseInt(c.points_nets, 10) || 0;
        return '<tr>'
            + '<td><strong>' + escHtml(c.nom_client || '—') + '</strong></td>'
            + '<td>' + escHtml(c.client_numero || '—') + '</td>'
            + '<td><code style="font-size:0.75rem;">' + escHtml(c.code_client || '—') + '</code></td>'
            + '<td>' + (parseInt(c.nb_vendeurs, 10) || 0) + '</td>'
            + '<td style="font-size:0.78rem;">' + escHtml(c.boutiques || '—') + '</td>'
            + '<td style="color:#166534; font-weight:600;">' + (parseInt(c.points_gagnes, 10) || 0) + '</td>'
            + '<td style="color:#b45309; font-weight:600;">' + (parseInt(c.points_utilises, 10) || 0) + '</td>'
            + '<td style="font-weight:700;">' + (nets > 0 ? '+' : '') + nets + '</td>'
            + '<td style="font-size:0.78rem; color:#64748b;">'
            + (c.dernier_mouvement ? escHtml(new Date(c.dernier_mouvement).toLocaleString('fr-FR')) : '—') + '</td>'
            + '</tr>';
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
    body.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:1rem;">Chargement...</td></tr>';
    modal.classList.add('active');
    modal.style.display = 'flex';

    try {
        const res = await fetch(APP_URL + '/api/fidelite/client/' + clientId + '/mouvements?limit=200');
        const data = await res.json();

        if (!data.success || !data.mouvements || data.mouvements.length === 0) {
            body.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:1rem; color:#64748b;">Aucun mouvement.</td></tr>';
            return;
        }

        const libelles = {
            gain: ['Gain', '#166534'],
            utilisation: ['Utilisation', '#b45309'],
            annulation_gain: ['Annulation (gain)', '#dc2626'],
            annulation_utilisation: ['Annulation (utilisation)', '#dc2626'],
            ajustement: ['Ajustement', '#64748b']
        };

        body.innerHTML = data.mouvements.map(m => {
            const lib = libelles[m.type] || [m.type, '#64748b'];
            const points = parseInt(m.points, 10) || 0;
            const signe = points > 0 ? '+' : '';
            return '<tr>'
                + '<td style="font-size:0.8rem;">' + escHtml(new Date(m.created_at).toLocaleString('fr-FR')) + '</td>'
                + '<td style="color:' + lib[1] + ';">' + escHtml(lib[0]) + '</td>'
                + '<td style="color:' + lib[1] + '; font-weight:600;">' + signe + points + '</td>'
                + '<td>' + (parseInt(m.solde_apres, 10) || 0) + '</td>'
                + '<td>' + Number(m.valeur_fc || 0).toFixed(2) + ' Fc</td>'
                // ⚠️ Le VENDEUR est la trace demandee : c'est le nom FIGE dans
                //    le mouvement (il survit a la suppression du vendeur).
                + '<td style="font-size:0.85rem; font-weight:600;">' + escHtml(m.vendeur_nom || '—') + '</td>'
                + '<td style="font-size:0.8rem;">' + escHtml(m.shop_nom || '—') + '</td>'
                + '<td style="font-size:0.8rem;">' + escHtml(m.numero_facture || '—') + '</td>'
                + '<td style="font-size:0.8rem; color:#64748b;">' + escHtml(m.motif || '') + '</td>'
                + '</tr>';
        }).join('');
    } catch (e) {
        body.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:1rem; color:#dc2626;">Erreur de chargement.</td></tr>';
    }
}

function fermerMouvementsFidelite() {
    const modal = document.getElementById('fidelite-mouvements-modal');
    if (!modal) return;
    modal.classList.remove('active');
    modal.style.display = 'none';
}

function escHtml(s) {
    const div = document.createElement('div');
    div.textContent = s == null ? '' : String(s);
    return div.innerHTML;
}
</script>
