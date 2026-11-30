<!-- Rapports Fiscaux Page -->
<div id="page-rapports" class="page <?= $page == 'rapports' ? 'active' : '' ?>">
  <div class="rpt-page-head">
    <div class="rpt-page-head-icon">
      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
        <polyline points="14 2 14 8 20 8"></polyline>
        <line x1="16" y1="13" x2="8" y2="13"></line>
        <line x1="16" y1="17" x2="8" y2="17"></line>
        <polyline points="10 9 9 9 8 9"></polyline>
      </svg>
    </div>
    <div>
      <h2 class="rpt-page-title">Rapports Fiscaux</h2>
      <?php if (($_SESSION['role'] ?? '') !== 'super_admin'): ?>
        <p class="rpt-page-sub">
          Boutique : <strong><?= htmlspecialchars($storeName ?? 'N/A') ?></strong>
        </p>
      <?php endif; ?>
    </div>
  </div>

  <?php if (($_SESSION['role'] ?? '') === 'super_admin'): ?>
    <div class="rpt-shop-filter-bar">
      <label for="report-shop-filter">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
          <polyline points="9 22 9 12 15 12 15 22"></polyline>
        </svg>
        Boutique
      </label>
      <select id="report-shop-filter">
        <option value="">Toutes les boutiques</option>
        <?php foreach (($shops ?? []) as $sh): ?>
          <option value="<?= $sh['id'] ?>"><?= htmlspecialchars($sh['nom']) ?> (<?= htmlspecialchars($sh['code']) ?>)</option>
        <?php endforeach; ?>
      </select>
      <span class="rpt-shop-filter-hint">« Toutes les boutiques » affiche des données agrégées (X et Z DGI). Un A-rapport doit être généré pour une boutique précise.</span>
    </div>
  <?php endif; ?>

  <!-- Action Cards -->
  <div class="rpt-cards-row">
    <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'])): ?>
      <button id="btn-a-report" class="rpt-action-card rpt-card-warning">
        <div class="rpt-card-icon">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
            <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
            <line x1="12" y1="22.08" x2="12" y2="12"></line>
          </svg>
        </div>
        <div class="rpt-card-body">
          <span class="rpt-card-title">A-rapport</span>
          <span class="rpt-card-desc">Detail des articles vendus</span>
        </div>
      </button>
    <?php endif; ?>
  </div>

  <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'], true)): ?>
    <!-- Rapport DGI / OSAT : lecture seule, séparée des rapports locaux -->
    <section id="dgi-report-panel" class="rpt-dgi-panel" data-super-admin="<?= ($_SESSION['role'] ?? '') === 'super_admin' ? '1' : '0' ?>">
      <div class="rpt-dgi-head">
        <div class="rpt-dgi-icon">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
            <polyline points="14 2 14 8 20 8"></polyline>
            <path d="M8 13h8M8 17h6"></path>
          </svg>
        </div>
        <div>
          <h3>Rapport DGI / OSAT</h3>
          <p>Agrégats fiscaux fournis par la DGI. Consultation en lecture seule.</p>
        </div>
      </div>

      <div class="rpt-dgi-body">
        <div class="rpt-dgi-periods">
          <label>
            Du
            <input type="date" id="dgi-report-from">
          </label>
          <label>
            Au
            <input type="date" id="dgi-report-to">
          </label>
        </div>
        <div class="rpt-dgi-actions">
          <button type="button" id="btn-dgi-x-report" class="rpt-btn-dgi-primary">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <line x1="18" y1="20" x2="18" y2="10"></line>
              <line x1="12" y1="20" x2="12" y2="4"></line>
              <line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
            X rapport DGI
          </button>
          <button type="button" id="btn-dgi-z-report" class="rpt-btn-dgi-secondary">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
              <polyline points="14 2 14 8 20 8"></polyline>
            </svg>
            Consulter la période Z
          </button>
          <button type="button" id="btn-dgi-z-closure" class="rpt-btn-dgi-danger">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="3" y="11" width="18" height="11" rx="2"></rect>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
            Clôturer la période Z
          </button>
        </div>
      </div>

      <div class="rpt-dgi-timing" id="dgi-report-timing">
        <span class="rpt-dgi-timing-label">Requête DGI :</span>
        <span class="rpt-dgi-timing-value" id="dgi-report-duration">—</span>
      </div>

      <div class="rpt-dgi-note">
        Le X DGI consulte une période sans effet de clôture. La clôture Z DGI
        enregistre la période auprès de la DGI et la période suivante démarrera à
        sa fin.
      </div>
    </section>
  <?php endif; ?>

  <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'], true)): ?>
    <!-- Export Excel : les 3 exports regroupés sur une seule ligne -->
    <section id="rpt-export-panel" class="rpt-export-panel">
      <div class="rpt-export-head">
        <div class="rpt-export-icon">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
            <polyline points="7 10 12 15 17 10"></polyline>
            <line x1="12" y1="15" x2="12" y2="3"></line>
          </svg>
        </div>
        <div>
          <h3>Export Excel</h3>
          <p>Télécharger le rapport affiché au format .xlsx</p>
        </div>
      </div>

      <div class="rpt-export-actions">
        <button type="button" id="btn-export-dgi-x" class="rpt-btn-export">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <line x1="18" y1="20" x2="18" y2="10"></line>
            <line x1="12" y1="20" x2="12" y2="4"></line>
            <line x1="6" y1="20" x2="6" y2="14"></line>
          </svg>
          Rapport X DGI
        </button>
        <button type="button" id="btn-export-dgi-z" class="rpt-btn-export">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
            <polyline points="14 2 14 8 20 8"></polyline>
          </svg>
          Période Z DGI
        </button>
        <button type="button" id="btn-export-a-report" class="rpt-btn-export">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
            <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
            <line x1="12" y1="22.08" x2="12" y2="12"></line>
          </svg>
          A-rapport
        </button>
      </div>

      <div class="rpt-export-note">
        L'export A-rapport relit le dernier A-rapport enregistré : il ne clôture
        aucune période. Le X utilise la période affichée ci-dessus.
      </div>
    </section>
  <?php endif; ?>

  <!-- Report Content -->
  <div id="report-content" class="rpt-content-area">
    <div class="rpt-empty-state">
      <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity: 0.4;">
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
        <polyline points="14 2 14 8 20 8"></polyline>
        <line x1="16" y1="13" x2="8" y2="13"></line>
        <line x1="16" y1="17" x2="8" y2="17"></line>
      </svg>
      <p>Selectionnez un type de rapport pour afficher les resultats</p>
    </div>
  </div>

  <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'])): ?>
    <!-- History Section -->
    <div class="rpt-history-section">
      <div class="rpt-history-grid">
        <div class="rpt-history-col">
          <div class="rpt-history-head">
            <div class="rpt-history-icon rpt-hist-icon-danger">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                <polyline points="14 2 14 8 20 8"></polyline>
              </svg>
            </div>
            <h3>Historique des Z-rapports</h3>
          </div>
          <div id="report-history-list" class="rpt-history-body"></div>
        </div>

        <div class="rpt-history-col">
          <div class="rpt-history-head">
            <div class="rpt-history-icon rpt-hist-icon-warning">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
                <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
                <line x1="12" y1="22.08" x2="12" y2="12"></line>
              </svg>
            </div>
            <h3>Historique des A-rapports</h3>
          </div>
          <div id="a-report-history-list" class="rpt-history-body"></div>
        </div>
      </div>
    </div>
  <?php endif; ?>
</div>

<style>
  /* ── Page Header ────────────────────────────── */
  .rpt-page-head {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 24px;
  }

  .rpt-page-head-icon {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    box-shadow: 0 4px 12px rgba(11, 94, 136, 0.3);
  }

  .rpt-page-title {
    margin: 0;
    font-size: 1.5rem;
    font-weight: 700;
    color: var(--foreground);
  }

  .rpt-page-sub {
    margin: 4px 0 0;
    font-size: 0.875rem;
    color: var(--muted);
  }

  /* ── Shop Filter Bar (super_admin) ──────────── */
  .rpt-shop-filter-bar {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px 14px;
    padding: 14px 24px;
    margin: 0 24px 20px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 14px;
    box-shadow: var(--shadow);
  }

  .rpt-shop-filter-bar label {
    display: flex;
    align-items: center;
    gap: 6px;
    font-weight: 600;
    font-size: 0.85rem;
    color: var(--foreground);
  }

  .rpt-shop-filter-bar label svg {
    color: var(--primary);
  }

  .rpt-shop-filter-bar select {
    padding: 0.5rem 0.75rem;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--background);
    color: var(--foreground);
    font-family: inherit;
    font-size: 0.875rem;
  }

  .rpt-shop-filter-hint {
    font-size: 0.75rem;
    color: var(--muted);
    flex-basis: 100%;
  }

  @media (min-width: 700px) {
    .rpt-shop-filter-hint {
      flex-basis: auto;
      margin-left: auto;
      text-align: right;
      max-width: 360px;
    }
  }

  /* ── Action Cards ───────────────────────────── */
  .rpt-cards-row {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 16px;
    padding: 0 24px 20px;
  }

  .rpt-action-card {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 18px 20px;
    border: none;
    border-radius: 14px;
    cursor: pointer;
    transition: all 0.2s ease;
    text-align: left;
    font-family: inherit;
    background: var(--card);
    box-shadow: var(--shadow);
    border: 1px solid var(--border);
  }

  .rpt-action-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
  }

  .rpt-action-card:active {
    transform: translateY(0);
  }

  .rpt-card-icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    color: #fff;
  }

  .rpt-card-warning .rpt-card-icon {
    background: linear-gradient(135deg, #f59e0b, #d97706);
    box-shadow: 0 4px 10px rgba(245, 158, 11, 0.25);
  }

  /* ── Panneau « Export Excel » ──────────────────── */
  .rpt-export-panel {
    margin: 0 24px 20px;
    border: 1px solid rgba(14, 165, 233, 0.22);
    border-radius: 14px;
    background: linear-gradient(135deg, rgba(14, 165, 233, 0.05), var(--card));
    box-shadow: var(--shadow);
    overflow: hidden;
  }

  .rpt-export-head {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border);
  }

  .rpt-export-icon {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    background: linear-gradient(135deg, #0ea5e9, #0369a1);
    flex-shrink: 0;
  }

  .rpt-export-head h3 {
    margin: 0;
    font-size: 0.95rem;
    font-weight: 700;
  }

  .rpt-export-head p {
    margin: 3px 0 0;
    color: var(--muted);
    font-size: 0.78rem;
  }

  /* Les 3 boutons d'export sont alignés sur UNE SEULE ligne : ils ont
     la même hauteur, le même padding et le même gap. */
  .rpt-export-actions {
    display: flex;
    align-items: stretch;
    justify-content: flex-start;
    gap: 10px;
    padding: 16px 20px;
    flex-wrap: wrap;
  }

  .rpt-btn-export {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-width: 170px;
    min-height: 40px;
    padding: 0 16px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--card);
    color: var(--foreground);
    font: inherit;
    font-size: 0.8rem;
    font-weight: 700;
    line-height: 1;
    white-space: nowrap;
    cursor: pointer;
    transition: all 0.15s;
  }

  .rpt-btn-export svg {
    flex: 0 0 auto;
  }

  .rpt-btn-export:hover {
    border-color: #0ea5e9;
    color: #0369a1;
    background: rgba(14, 165, 233, 0.05);
  }

  .rpt-btn-export:focus-visible {
    outline: 2px solid #0ea5e9;
    outline-offset: 2px;
  }

  .rpt-btn-export:disabled {
    opacity: 0.55;
    cursor: not-allowed;
    filter: none;
  }

  .rpt-export-note {
    padding: 10px 20px 12px;
    border-top: 1px dashed var(--border);
    color: var(--muted);
    font-size: 0.74rem;
    line-height: 1.45;
  }

  .rpt-card-body {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .rpt-card-title {
    font-size: 1rem;
    font-weight: 700;
    color: var(--foreground);
  }

  .rpt-card-desc {
    font-size: 0.8rem;
    color: var(--muted);
  }

  /* ── Report Content Area ────────────────────── */
  .rpt-content-area {
    margin: 0 24px 24px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 28px;
    min-height: 240px;
    box-shadow: var(--shadow);
  }

  .rpt-empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    padding: 3rem 0;
    color: var(--muted);
    text-align: center;
  }

  .rpt-empty-state p {
    font-size: 0.9rem;
  }

  /* ── Report Header (inside content) ─────────── */
  .rpt-report-header {
    margin-bottom: 1.5rem;
    padding-bottom: 1.25rem;
    border-bottom: 2px solid var(--border);
  }

  .rpt-report-header h2 {
    margin: 0 0 0.5rem;
    font-size: 1.25rem;
    font-weight: 700;
  }

  .rpt-report-header .rpt-meta-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 20px;
    font-size: 0.825rem;
    color: var(--muted);
    margin-top: 6px;
  }

  .rpt-report-header .rpt-meta-tag {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 10px;
    border-radius: 20px;
    background: var(--background);
    font-weight: 600;
    color: var(--foreground);
  }

  /* ── Report Sections ────────────────────────── */
  .rpt-section {
    margin: 1.25rem 0;
  }

  .rpt-section h4 {
    margin: 0 0 0.75rem;
    font-size: 0.85rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--primary);
    padding-bottom: 0.5rem;
    border-bottom: 2px solid var(--border);
  }

  /* ── Report Tables ──────────────────────────── */
  .rpt-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    text-align: left;
    border-radius: 10px;
    overflow: hidden;
    border: 1px solid var(--border);
  }

  .rpt-table th,
  .rpt-table td {
    padding: 0.7rem 1rem;
    border-bottom: 1px solid var(--border);
    font-size: 0.85rem;
  }

  .rpt-table th {
    font-weight: 700;
    background: var(--background);
    color: var(--foreground);
    text-transform: uppercase;
    font-size: 0.72rem;
    letter-spacing: 0.04em;
  }

  .rpt-table tbody tr:last-child td {
    border-bottom: none;
  }

  .rpt-table tbody tr:nth-child(even) {
    background: rgba(0, 0, 0, 0.015);
  }

  .rpt-table tbody tr:hover {
    background: rgba(11, 94, 136, 0.04);
  }

  .rpt-table tr.rpt-totals-row {
    font-weight: 700;
    background: linear-gradient(90deg, rgba(11, 94, 136, 0.06), rgba(11, 94, 136, 0.02));
  }

  .rpt-table tr.rpt-totals-row td {
    border-top: 2px solid var(--primary);
  }

  /* ── Stat Pills (for totals) ────────────────── */
  .rpt-stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
    margin: 1rem 0;
  }

  .rpt-stat-pill {
    padding: 16px 20px;
    border-radius: 12px;
    background: var(--background);
    border: 1px solid var(--border);
  }

  .rpt-stat-pill .rpt-stat-label {
    font-size: 0.7rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--muted);
    margin-bottom: 6px;
  }

  .rpt-stat-pill .rpt-stat-value {
    font-size: 1.35rem;
    font-weight: 800;
    color: var(--foreground);
  }

  .rpt-stat-pill.rpt-stat-accent {
    background: linear-gradient(135deg, rgba(11, 94, 136, 0.08), rgba(11, 94, 136, 0.02));
    border-color: rgba(11, 94, 136, 0.2);
  }

  .rpt-stat-pill.rpt-stat-accent .rpt-stat-value {
    color: var(--primary);
  }

  .rpt-stat-pill.rpt-stat-success {
    background: linear-gradient(135deg, rgba(16, 185, 129, 0.08), rgba(16, 185, 129, 0.02));
    border-color: rgba(16, 185, 129, 0.2);
  }

  .rpt-stat-pill.rpt-stat-success .rpt-stat-value {
    color: var(--success);
  }

  .rpt-stat-pill.rpt-stat-danger {
    background: linear-gradient(135deg, rgba(239, 68, 68, 0.08), rgba(239, 68, 68, 0.02));
    border-color: rgba(239, 68, 68, 0.2);
  }

  .rpt-stat-pill.rpt-stat-danger .rpt-stat-value {
    color: var(--danger);
  }

  /* ── Print Button ───────────────────────────── */
  .rpt-print-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin-top: 1.5rem;
    padding: 0.65rem 1.5rem;
    border: none;
    border-radius: 10px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: #fff;
    font-weight: 600;
    font-size: 0.875rem;
    cursor: pointer;
    transition: all 0.15s;
    font-family: inherit;
    box-shadow: 0 4px 12px rgba(11, 94, 136, 0.25);
  }

  .rpt-print-btn:hover {
    transform: translateY(-1px);
    opacity: 0.95;
  }

  /* ── Loading & Error ────────────────────────── */
  .rpt-loading {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12px;
    padding: 3rem 0;
    color: var(--muted);
  }

  .rpt-spinner {
    width: 36px;
    height: 36px;
    border: 3px solid var(--border);
    border-top-color: var(--primary);
    border-radius: 50%;
    animation: rpt-spin 0.7s linear infinite;
  }

  @keyframes rpt-spin {
    to {
      transform: rotate(360deg);
    }
  }

  .rpt-error {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 1rem 1.25rem;
    border-radius: 10px;
    background: rgba(239, 68, 68, 0.08);
    border: 1px solid rgba(239, 68, 68, 0.2);
    color: var(--danger);
    font-weight: 600;
  }

  /* ── History Section ────────────────────────── */
  .rpt-history-section {
    padding: 0 24px 24px;
  }

  .rpt-history-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
  }

  @media (max-width: 768px) {
    .rpt-history-grid {
      grid-template-columns: 1fr;
    }
  }

  .rpt-history-col {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 14px;
    overflow: hidden;
    box-shadow: var(--shadow);
  }

  .rpt-history-head {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border);
    background: var(--background);
  }

  .rpt-history-head h3 {
    margin: 0;
    font-size: 0.9rem;
    font-weight: 700;
  }

  .rpt-history-icon {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    flex-shrink: 0;
  }

  .rpt-hist-icon-danger {
    background: linear-gradient(135deg, #ef4444, #dc2626);
  }

  .rpt-hist-icon-warning {
    background: linear-gradient(135deg, #f59e0b, #d97706);
  }

  .rpt-origin-badge {
    display: inline-block;
    margin-top: 3px;
    padding: 1px 6px;
    border-radius: 999px;
    font-size: 0.6rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
  }

  .rpt-origin-local {
    background: rgba(100, 116, 139, 0.15);
    color: #475569;
  }

  .rpt-origin-dgi {
    background: rgba(11, 94, 136, 0.15);
    color: var(--primary);
  }

  .rpt-history-body {
    padding: 0;
  }

  .rpt-history-empty {
    padding: 1.5rem;
    text-align: center;
    color: var(--muted);
    font-size: 0.85rem;
  }

  /* ── Pagination ─────────────────────────────── */
  .rpt-pagination {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 12px 16px;
    flex-wrap: wrap;
  }

  .rpt-page-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 34px;
    height: 34px;
    padding: 0 8px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--card);
    color: var(--foreground);
    font-size: 0.825rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.15s;
    font-family: inherit;
  }

  .rpt-page-btn:hover:not(:disabled):not(.rpt-page-active) {
    border-color: var(--primary);
    color: var(--primary);
    background: rgba(11, 94, 136, 0.04);
  }

  .rpt-page-btn:disabled {
    opacity: 0.4;
    cursor: not-allowed;
  }

  .rpt-page-active {
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: #fff;
    border-color: var(--primary-dark);
    box-shadow: 0 2px 6px rgba(11, 94, 136, 0.25);
  }

  .rpt-page-ellipsis {
    display: inline-flex;
    align-items: center;
    padding: 0 4px;
    color: var(--muted);
    font-size: 0.825rem;
  }

  .rpt-page-info {
    margin-left: 8px;
    font-size: 0.75rem;
    color: var(--muted);
    font-weight: 600;
  }

  /* ── Rapport DGI / OSAT ──────────────────────────────── */
  .rpt-dgi-panel {
    margin: 0 24px 20px;
    border: 1px solid rgba(11, 94, 136, 0.2);
    border-radius: 14px;
    background: linear-gradient(135deg, rgba(11, 94, 136, 0.05), var(--card));
    box-shadow: var(--shadow);
    overflow: hidden;
  }

  .rpt-dgi-head {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border);
  }

  .rpt-dgi-icon {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    flex-shrink: 0;
  }

  .rpt-dgi-head h3 {
    margin: 0;
    font-size: 0.95rem;
    font-weight: 700;
  }

  .rpt-dgi-head p {
    margin: 3px 0 0;
    color: var(--muted);
    font-size: 0.78rem;
  }

  .rpt-dgi-body {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
    padding: 16px 20px;
    flex-wrap: wrap;
  }

  .rpt-dgi-periods {
    display: flex;
    align-items: flex-end;
    gap: 12px;
  }

  .rpt-dgi-periods label {
    display: flex;
    flex-direction: column;
    gap: 5px;
    color: var(--muted);
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
  }

  .rpt-dgi-periods input {
    height: 38px;
    min-width: 160px;
    padding: 0 10px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--card);
    color: var(--foreground);
    font: inherit;
  }

  .rpt-dgi-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }

  /* Base commune aux 3 boutons DGI : le bouton de clôture (danger) doit
     hériter de la même mise en page que ses voisins (flex, gap, hauteur,
     arrondis, graisse du texte) — sinon il s'affiche déformé. */
  .rpt-btn-dgi-primary,
  .rpt-btn-dgi-secondary,
  .rpt-btn-dgi-danger {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 38px;
    padding: 0 14px;
    border-radius: 8px;
    font: inherit;
    font-size: 0.8rem;
    font-weight: 700;
    line-height: 1;
    white-space: nowrap;
    cursor: pointer;
    transition: all 0.15s;
  }

  /* L'icône ne doit jamais s'écraser ni se déformer dans la ligne flex. */
  .rpt-btn-dgi-primary svg,
  .rpt-btn-dgi-secondary svg,
  .rpt-btn-dgi-danger svg {
    flex: 0 0 auto;
  }

  .rpt-btn-dgi-primary {
    border: 1px solid var(--primary);
    background: var(--primary);
    color: #fff;
  }

  .rpt-btn-dgi-secondary {
    border: 1px solid var(--border);
    background: var(--card);
    color: var(--foreground);
  }

  .rpt-btn-dgi-danger {
    border: 1px solid var(--danger);
    background: var(--danger);
    color: #fff;
    box-shadow: 0 2px 6px rgba(239, 68, 68, 0.25);
  }

  .rpt-btn-dgi-primary:hover {
    filter: brightness(0.95);
  }

  .rpt-btn-dgi-secondary:hover {
    border-color: var(--primary);
    color: var(--primary);
  }

  .rpt-btn-dgi-danger:hover {
    filter: brightness(0.95);
  }

  .rpt-btn-dgi-primary:focus-visible,
  .rpt-btn-dgi-secondary:focus-visible {
    outline: 2px solid var(--primary);
    outline-offset: 2px;
  }

  .rpt-btn-dgi-danger:focus-visible {
    outline: 2px solid var(--danger);
    outline-offset: 2px;
  }

  .rpt-btn-dgi-primary:disabled,
  .rpt-btn-dgi-secondary:disabled,
  .rpt-btn-dgi-danger:disabled {
    opacity: 0.55;
    cursor: not-allowed;
    filter: none;
    box-shadow: none;
  }

  .rpt-dgi-timing {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    border-top: 1px dashed var(--border);
    font-size: 0.74rem;
  }

  .rpt-dgi-timing-label {
    color: var(--muted);
    font-weight: 700;
    text-transform: uppercase;
    font-size: 0.7rem;
  }

  .rpt-dgi-timing-value {
    color: var(--primary);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
  }

  .rpt-dgi-reset {
    padding: 5px 10px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--card);
    color: var(--muted);
    font: inherit;
    font-size: 0.74rem;
    font-weight: 600;
    cursor: pointer;
  }

  .rpt-dgi-reset:hover {
    border-color: var(--primary);
    color: var(--primary);
  }

  .rpt-dgi-note {
    padding: 10px 20px 12px;
    border-top: 1px dashed var(--border);
    color: var(--muted);
    font-size: 0.74rem;
    line-height: 1.45;
  }

  .rpt-dgi-source {
    display: inline-flex;
    align-items: center;
    margin-bottom: 10px;
    padding: 3px 8px;
    border-radius: 999px;
    background: rgba(11, 94, 136, 0.1);
    color: var(--primary);
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  .rpt-warning-box {
    margin-top: 16px;
    padding: 12px 14px;
    border: 1px solid rgba(245, 158, 11, 0.3);
    border-radius: 10px;
    background: rgba(245, 158, 11, 0.08);
    color: #92400e;
  }

  .rpt-warning-box strong {
    display: block;
    margin-bottom: 5px;
  }

  .rpt-warning-box ul {
    margin: 0;
    padding-left: 20px;
  }

  @media (max-width: 600px) {
    .rpt-cards-row {
      grid-template-columns: 1fr;
    }

    .rpt-dgi-panel {
      margin-left: 12px;
      margin-right: 12px;
    }

    .rpt-dgi-body {
      align-items: stretch;
      flex-direction: column;
    }

    .rpt-dgi-periods {
      align-items: stretch;
      flex-direction: column;
    }

    .rpt-dgi-periods input {
      width: 100%;
    }

    .rpt-dgi-actions {
      flex-direction: column;
    }

    .rpt-btn-dgi-primary,
    .rpt-btn-dgi-secondary,
    .rpt-btn-dgi-danger {
      width: 100%;
    }

    .rpt-export-panel {
      margin-left: 12px;
      margin-right: 12px;
    }

    /* Sur mobile, les 3 boutons d'export s'empilent : ils restent
       alignés (même largeur) plutôt que de déborder. */
    .rpt-export-actions {
      flex-direction: column;
    }

    .rpt-btn-export {
      width: 100%;
      min-width: 0;
    }
  }
</style>