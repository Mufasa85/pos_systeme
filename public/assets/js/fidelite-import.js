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
            const soldeAvant = l.solde_avant === null || l.solde_avant === undefined
                ? '—' : l.solde_avant;
            const soldeApres = l.solde_apres === null || l.solde_apres === undefined
                ? '—' : l.solde_apres;

            // Le fond de ligne suit le statut : on repère d'un coup d'oeil
            // ce qui va être écrit et ce qui sera refusé.
            const fond = statut === 'rejete' ? ' class="is-rejete"' : '';

            // Le padding des cellules est porte par `fidelite.css`.
            return '<tr' + fond + '>'
                + '<td class="fid-muted">' + l.ligne + '</td>'
                + '<td>' + badgeStatutImport(statut) + '</td>'
                + '<td>' + echapperHtml(l.nom || '') + '</td>'
                + '<td>' + echapperHtml(l.telephone || '') + '</td>'
                + '<td class="num">' + soldeAvant + '</td>'
                + '<td class="num"><strong>' + soldeApres + '</strong></td>'
                + '<td class="fid-muted">' + echapperHtml(l.message || '') + '</td>'
                + '</tr>';
        }).join('');

        if (!lignes.length) {
            corps.innerHTML = '<tr><td colspan="7">'
                + '<div class="fid-empty">'
                + '<span class="fid-empty-icon" aria-hidden="true">'
                + '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
                + 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                + '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>'
                + '<polyline points="14 2 14 8 20 8"></polyline></svg></span>'
                + '<span class="fid-empty-title">Aucune ligne dans le fichier</span>'
                + '<span class="fid-empty-text">Le fichier ne contient aucune ligne à importer.</span>'
                + '</div></td></tr>';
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

        // Compteurs alignes sur les tuiles d'indicateurs de la page.
        const carte = (libelle, valeur, variante) =>
            '<div class="fid-resume-card' + (variante ? ' ' + variante : '') + '">'
            + '<div class="lbl">' + libelle + '</div>'
            + '<div class="num">' + valeur + '</div>'
            + '</div>';

        zone.innerHTML = '<div style="font-weight:600; margin-bottom:0.2rem;">' + titre + '</div>'
            + '<div style="font-size:0.82rem; color:var(--muted); margin-bottom:0.9rem;">' + detail + '</div>'
            + '<div class="fid-resume-cards">'
            + carte('Lignes', summary.total || 0, '')
            + carte('Créés', summary.crees || 0, 'is-gain')
            + carte('Mis à jour', summary.mis_a_jour || 0, 'is-info')
            + carte('Rejetés', summary.rejetes || 0, 'is-risk')
            + '</div>';
    }
}

/**
 * Badge de statut (memes couleurs que les types de mouvement).
 *
 * @param {string} statut
 * @returns {string}
 */
function badgeStatutImport(statut) {
    if (statut === 'cree') {
        return '<span class="fid-badge is-gain">Créé</span>';
    }
    if (statut === 'mis_a_jour') {
        return '<span class="fid-badge is-neutral">Mis à jour</span>';
    }
    if (statut === 'rejete') {
        return '<span class="fid-badge is-risk">Rejeté</span>';
    }
    return '<span class="fid-badge is-neutral">' + echapperHtml(statut || '') + '</span>';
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
    zone.innerHTML = '<div class="fid-note is-alert">'
        + '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        + 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        + '<circle cx="12" cy="12" r="9"></circle>'
        + '<line x1="12" y1="8" x2="12" y2="12"></line>'
        + '<line x1="12" y1="16" x2="12.01" y2="16"></line></svg>'
        + '<div>' + echapperHtml(message) + '</div></div>';
}

/**
 * Echappe le HTML (les noms de clients viennent du fichier).
 */
function echapperHtml(texte) {
    const div = document.createElement('div');
    div.textContent = texte === null || texte === undefined ? '' : String(texte);
    return div.innerHTML;
}
