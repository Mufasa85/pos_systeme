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
<div id="page-fidelite" class="page <?= ($page ?? '') == 'fidelite' ? 'active' : '' ?>">
    <div class="page-header">
        <h2>Fidélité</h2>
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

    <!-- ── Historique (chargé en AJAX) ──────────────────────────────────── -->
    <div id="fidelite-mouvements-modal" class="modal-overlay" style="display:none;">
        <div class="modal" style="max-width: 720px; width: 92%; max-height: 80vh; overflow: auto;">
            <div class="modal-header">
                <h3 id="fidelite-mouvements-title">Mouvements</h3>
                <button class="close-modal" onclick="fermerMouvementsFidelite()">&times;</button>
            </div>
            <div class="modal-body">
                <table class="data-table" style="width:100%; border-collapse:collapse;">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Points</th>
                            <th>Solde après</th>
                            <th>Valeur</th>
                            <th>Magasin</th>
                            <th>Motif</th>
                        </tr>
                    </thead>
                    <tbody id="fidelite-mouvements-body">
                        <tr><td colspan="7" style="text-align:center; padding:1rem;">Chargement...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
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
                + '<td style="font-size:0.8rem;">' + escHtml(m.shop_nom || '—') + '</td>'
                + '<td style="font-size:0.8rem; color:#64748b;">' + escHtml(m.motif || '') + '</td>'
                + '</tr>';
        }).join('');
    } catch (e) {
        body.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:1rem; color:#dc2626;">Erreur de chargement.</td></tr>';
    }
}

function fermerMouvementsFidelite() {
    const modal = document.getElementById('fidelite-mouvements-modal');
    if (modal) modal.style.display = 'none';
}

function escHtml(s) {
    const div = document.createElement('div');
    div.textContent = s == null ? '' : String(s);
    return div.innerHTML;
}
</script>
