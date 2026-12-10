/**
 * IMPORT DE CLIENTS + POINTS DE FIDELITE (Excel)
 * ==============================================
 *
 * Flux en 3 etapes (comme l'import produits) :
 *
 *   1. FORMULAIRE  : on choisit le fichier .xlsx, on clique sur « Analyser ».
 *   2. RAPPORT     : le serveur a analyse le fichier SANS ecrire. L'admin
 *                    voit le detail ligne par ligne (crees / mis a jour /
 *                    rejetés) et decide.
 *   3. IMPORT      : on clique sur « Importer ». Le serveur ecrit.
 *
 * ⚠️ Le bouton « Importer » n'apparait QUE si l'analyse a reussi et qu'au
 *    moins une ligne est importable. On ne peut donc pas importer un
 *    fichier qu'on n'a pas vu analyse.
 */

/** Resultat de la derniere analyse (sert a l'affichage du rapport). */
let fideliteImportAnalyse = null;

/** Fichier choisi par l'utilisateur (garde en memoire entre les etapes). */
let fideliteImportFichier = null;

/**
 * Ouvre la modale d'import.
 *
 * ⚠️ Le vocabulaire des modales du projet (cf. `styles.css`) :
 *   `.modal { display: none }` et `.modal.active { display: flex }`.
 *   Il faut donc AJOUTER la classe `active` — un `display:flex` en inline
 *   ne suffit pas, la boîte `.modal-content` resterait à `display:none`.
 */
function ouvrirModalImportFidelite() {
    const modal = document.getElementById('fidelite-import-modal');

    if (!modal) return;

    fideliteImportAnalyse = null;
    fideliteImportFichier = null;

    const input = document.getElementById('fidelite-import-fichier');

    if (input) input.value = '';

    const message = document.getElementById('fidelite-import-message');

    if (message) {
        message.style.display = 'none';
        message.innerHTML = '';
    }

    basculerEtapeImportFidelite('form');

    modal.classList.add('active');
    modal.style.display = 'flex';
}

/**
 * Ferme la modale d'import.
 */
function fermerModalImportFidelite() {
    const modal = document.getElementById('fidelite-import-modal');

    if (!modal) return;

    modal.classList.remove('active');
    modal.style.display = 'none';
}

/**
 * Affiche une etape et masque les autres.
 *
 * @param {string} etape 'form' | 'rapport'
 */
function basculerEtapeImportFidelite(etape) {
    const form = document.getElementById('fidelite-import-etape-form');
    const rapport = document.getElementById('fidelite-import-etape-rapport');
    const btnAnalyser = document.getElementById('fidelite-import-analyser');
    const btnImporter = document.getElementById('fidelite-import-importer');

    if (form) form.style.display = etape === 'form' ? '' : 'none';
    if (rapport) rapport.style.display = etape === 'rapport' ? '' : 'none';

    if (btnAnalyser) btnAnalyser.style.display = etape === 'form' ? '' : 'none';
    if (btnImporter) btnImporter.style.display = etape === 'rapport' ? '' : 'none';
}

/**
 * Telecharge le gabarit Excel.
 */
function telechargerGabaritImportFidelite() {
    window.location.href = APP_URL + '/api/fidelite/import/template';
}

/**
 * Garde le fichier choisi : il faut le renvoyer a l'etape d'import.
 */
function onFichierImportFideliteChoisi() {
    const input = document.getElementById('fidelite-import-fichier');

    fideliteImportFichier = input && input.files && input.files[0] ? input.files[0] : null;

    const info = document.getElementById('fidelite-import-fichier-info');

    if (info && fideliteImportFichier) {
        info.textContent = fideliteImportFichier.name
            + ' (' + Math.round(fideliteImportFichier.size / 1024) + ' Ko)';
    } else if (info) {
        info.textContent = '';
    }
}

/**
 * Envoie le fichier pour ANALYSE (dry-run : aucune ecriture).
 */
async function analyserImportFidelite() {
    if (!fideliteImportFichier) {
        alert('Choisissez d\'abord un fichier Excel (.xlsx).');
        return;
    }

    const btn = document.getElementById('fidelite-import-analyser');

    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Analyse en cours...';
    }

    try {
        const fd = new FormData();
        fd.append('file', fideliteImportFichier);

        const res = await fetch(APP_URL + '/api/fidelite/import/analyse', {
            method: 'POST',
            body: fd,
        });

        const data = await res.json();

        if (!res.ok || !data.success) {
            afficherErreurImportFidelite(data.message || data.error || 'Analyse impossible.');
            return;
        }

        if (data.erreurs && data.erreurs.length) {
            afficherErreurImportFidelite(data.erreurs.join('\n'));
            return;
        }

        fideliteImportAnalyse = data;
        afficherRapportImportFidelite(data);
        basculerEtapeImportFidelite('rapport');
    } catch (e) {
        afficherErreurImportFidelite('Erreur réseau : ' + e.message);
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Analyser le fichier';
        }
    }
}

/**
 * Importe le fichier (ecriture effective).
 */
async function executerImportFidelite() {
    if (!fideliteImportFichier) {
        alert('Fichier introuvable. Re-choisissez le fichier.');
        return;
    }

    const btn = document.getElementById('fidelite-import-importer');

    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Import en cours...';
    }

    try {
        const fd = new FormData();
        fd.append('file', fideliteImportFichier);
        fd.append('nom_source', document.getElementById('fidelite-import-source')
            ? document.getElementById('fidelite-import-source').value
            : '');

        const res = await fetch(APP_URL + '/api/fidelite/import/executer', {
            method: 'POST',
            body: fd,
        });

        const data = await res.json();

        if (!res.ok) {
            afficherErreurImportFidelite(data.message || data.error || 'Import impossible.');
            return;
        }

        afficherRapportImportFidelite(data, true);

        // On recharge la page : la liste des comptes affichee doit
        // refléter les clients qui viennent d'etre importes.
        setTimeout(() => window.location.reload(), 2500);
    } catch (e) {
        afficherErreurImportFidelite('Erreur réseau : ' + e.message);
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Lancer l\'import';
        }
    }
}

/**
 * Affiche le rapport ligne par ligne.
 *
 * @param {object} data      Reponse du serveur
 * @param {boolean} importe  true si l'import vient d'etre execute
 */
function afficherRapportImportFidelite(data, importe = false) {
    const summary = data.summary || {};
    const corps = document.getElementById('fidelite-import-rapport-body');

    if (corps) {
        const lignes = data.lignes || [];

        corps.innerHTML = lignes.map(l => {
            const statut = l.statut;
            const couleur = statut === 'cree' ? '#059669'
                : statut === 'mis_a_jour' ? '#2563eb'
                    : '#dc2626';
            const soldeAvant = l.solde_avant === null || l.solde_avant === undefined
                ? '—' : l.solde_avant;
            const soldeApres = l.solde_apres === null || l.solde_apres === undefined
                ? '—' : l.solde_apres;

            // Le fond de ligne suit le statut : on repère d'un coup d'oeil
            // ce qui va être écrit et ce qui sera refusé.
            const fond = statut === 'rejete' ? 'background:#fef2f2;' : '';

            // Le padding des cellules est porte par `fidelite.css`.
            return '<tr style="' + fond + '">'
                + '<td style="color:var(--muted);">' + l.ligne + '</td>'
                + '<td><span style="color:' + couleur
                + '; font-weight:600; font-size:0.78rem;">'
                + libelleStatutImport(statut) + '</span></td>'
                + '<td>' + echapperHtml(l.nom || '') + '</td>'
                + '<td style="font-variant-numeric:tabular-nums;">'
                + echapperHtml(l.telephone || '') + '</td>'
                + '<td style="text-align:right; font-variant-numeric:tabular-nums;">'
                + soldeAvant + '</td>'
                + '<td style="text-align:right; font-weight:600; font-variant-numeric:tabular-nums;">'
                + soldeApres + '</td>'
                + '<td style="font-size:0.78rem; color:'
                + (statut === 'rejete' ? '#b91c1c' : 'var(--muted)') + ';">'
                + echapperHtml(l.message || '') + '</td>'
                + '</tr>';
        }).join('');

        if (!lignes.length) {
            corps.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:1.5rem; color:var(--muted);">'
                + 'Aucune ligne dans le fichier.</td></tr>';
        }
    }

    const zone = document.getElementById('fidelite-import-rapport-resume');

    if (zone) {
        const titre = importe ? 'Import terminé' : 'Analyse terminée — rien n\'a encore été écrit';
        const detail = importe
            ? (summary.crees || 0) + ' client(s) créé(s), '
                + (summary.mis_a_jour || 0) + ' mis à jour, '
                + (summary.rejetes || 0) + ' rejeté(s).'
            : 'Vérifiez le détail ci-dessous, puis lancez l\'import si tout est correct.';

        // Compteurs alignes sur les cartes d'indicateurs de la page.
        const carte = (libelle, valeur, couleur, fond) =>
            '<div style="flex:1 1 110px; background:' + fond + '; border:1px solid var(--border);'
            + ' border-radius:var(--radius); padding:0.65rem 0.8rem;">'
            + '<div style="font-size:0.68rem; color:var(--muted); text-transform:uppercase;'
            + ' letter-spacing:0.05em;">' + libelle + '</div>'
            + '<div style="font-size:1.3rem; font-weight:700; margin-top:2px; color:' + couleur + ';">'
            + valeur + '</div>'
            + '</div>';

        zone.innerHTML = '<div style="font-weight:600; margin-bottom:0.2rem;">' + titre + '</div>'
            + '<div style="font-size:0.82rem; color:var(--muted); margin-bottom:0.9rem;">' + detail + '</div>'
            + '<div style="display:flex; gap:0.75rem; flex-wrap:wrap;">'
            + carte('Lignes', summary.total || 0, 'var(--foreground)', 'var(--card)')
            + carte('Créés', summary.crees || 0, '#047857', '#ecfdf5')
            + carte('Mis à jour', summary.mis_a_jour || 0, '#1d4ed8', '#eff6ff')
            + carte('Rejetés', summary.rejetes || 0, '#b91c1c', '#fef2f2')
            + '</div>';
    }
}

/**
 * Libelle lisible d'un statut.
 */
function libelleStatutImport(statut) {
    if (statut === 'cree') return 'Créé';
    if (statut === 'mis_a_jour') return 'Mis à jour';
    if (statut === 'rejete') return 'Rejeté';
    return statut || '';
}

/**
 * Affiche une erreur dans la zone de message.
 */
function afficherErreurImportFidelite(message) {
    const zone = document.getElementById('fidelite-import-message');

    if (!zone) {
        alert(message);
        return;
    }

    zone.style.display = '';
    zone.innerHTML = '<div style="background:#fef2f2; border:1px solid #fecaca; '
        + 'border-left:3px solid var(--danger); border-radius:var(--radius); '
        + 'color:#991b1b; padding:0.8rem 1rem; font-size:0.85rem; line-height:1.6; '
        + 'white-space:pre-line;">' + echapperHtml(message) + '</div>';
}

/**
 * Echappe le HTML (les noms de clients viennent du fichier).
 */
function echapperHtml(texte) {
    const div = document.createElement('div');
    div.textContent = texte === null || texte === undefined ? '' : String(texte);
    return div.innerHTML;
}
