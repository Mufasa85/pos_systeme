<!DOCTYPE html>
<html lang="fr">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?php $headerTitleName = ($_SESSION['role'] ?? '') === 'super_admin' ? ($companyName ?? ($companyInfo['name'] ?? ($storeName ?? 'Mon Magasin'))) : ($storeName ?? 'Mon Magasin'); ?>
  <title id="page-title-base">Caisse - <?= htmlspecialchars($headerTitleName) ?></title>


  <!-- Favicon & Icons -->
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
  <link rel="icon" type="image/x-icon" href="/assets/img/favicon.ico">
  <link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="/assets/img/favicon-16x16.png">
  <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">

  <!-- Meta Tags -->
  <?php $headerTitleName = ($_SESSION['role'] ?? '') === 'super_admin' ? ($companyName ?? ($companyInfo['name'] ?? ($storeName ?? 'Mon Magasin'))) : ($storeName ?? 'Mon Magasin'); ?>
  <meta name="description" content="Système de caisse POS - <?= htmlspecialchars($headerTitleName) ?> - Gestion des ventes, recharges et factures">
  <meta name="keywords" content="caisse, POS, vente, facturation, <?= htmlspecialchars($headerTitleName) ?>">
  <meta name="author" content="<?= htmlspecialchars($headerTitleName) ?>">

  <meta name="robots" content="noindex, nofollow">

  <!-- Open Graph / Facebook -->
  <meta property="og:type" content="website">
  <meta property="og:url" content="<?= (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $_SERVER['REQUEST_URI'] ?>">
  <meta property="og:title" content="Caisse - <?= htmlspecialchars($storeName ?? 'Mon Magasin') ?>">
  <meta property="og:description" content="Système de caisse POS - Gestion des ventes, recharges Electricité/Eau et factures">
  <meta property="og:image" content="/assets/img/og-image.png">
  <meta property="og:locale" content="fr_CD">
  <meta property="og:site_name" content="<?= htmlspecialchars($storeName ?? 'POS System') ?>">

  <!-- Twitter -->
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="Caisse - <?= htmlspecialchars($storeName ?? 'Mon Magasin') ?>">
  <meta name="twitter:description" content="Système de caisse POS - Gestion des ventes et factures">
  <meta name="twitter:image" content="/assets/img/og-image.png">

  <!-- Theme Color -->
  <meta name="theme-color" content="#1a1e64">
  <meta name="msapplication-TileColor" content="#1a1e64">
  <meta name="msapplication-config" content="/assets/img/browserconfig.xml">

  <link rel="stylesheet" href="/assets/css/styles.css?v=10100299">
  <link rel="stylesheet" href="/assets/css/mobile-caisse.css?v=10099999">
  <?php if (($page ?? '') === 'payroll'): ?>
    <link rel="stylesheet" href="/assets/css/payroll.css?v=199999">
  <?php endif; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
  <script>
    const APP_URL = window.location.origin;
    // Numéro de support OSAT imprimé sous « Powered By Osat » sur tous les
    // documents imprimés. Source unique : `config/config.php` (OSAT_SUPPORT_PHONE).
    // ⚠️ Affectation EXPLICITE à `window` : une déclaration `const` au
    //    top-level ne crée PAS de propriété window (contrairement à `var`),
    //    et osat-branding.js lit `window.OSAT_SUPPORT_PHONE`.
    window.OSAT_SUPPORT_PHONE = <?= json_encode(\App\Core\Branding::supportPhone()) ?>;
    const CURRENT_USER = <?= json_encode([
                            'id' => $_SESSION['user_id'] ?? null,
                            'username' => $_SESSION['nom_utilisateur'] ?? '',
                            'fullName' => $_SESSION['nom_complet'] ?? '',
                            'role' => $_SESSION['role'] ?? 'vendeur',
                            'agentCode' => $_SESSION['agent_code'] ?? '',
                            'shopId' => $_SESSION['shop_id'] ?? null,
                          ]) ?>;

    // ── Feature flags exposés au JS ──────────────────────────────────
    // `hotel`, `snelregideso` et `paie` proviennent du cache de session
    // 'feature_access_cache' (TTL 300 s), alimenté par l'API OSAT.
    //
    // `extras` est un cas particulier : il ne dépend PAS de l'API mais de la
    // configuration par boutique (`shops.acces_extras`, cochée par le
    // super_admin dans /shops). Il est calculé côté serveur par
    // PageController::render() (la boutique y est déjà chargée) et reflété
    // ici pour être consommé par le JS.
    // Utilisé par le bouton « Extras » de /caisse (imputation hôtel).
    const FEATURE_FLAGS = <?= json_encode((function () use ($data) {
                            $fc = $_SESSION['feature_access_cache'] ?? null;
                            $apiFlags = ['hotel' => false, 'snelregideso' => false, 'paie' => false];
                            if ($fc !== null && isset($fc['expires_at']) && $fc['expires_at'] > time()) {
                              $f = $fc['flags'] ?? [];
                              $apiFlags = [
                                'hotel'        => !empty($f['hotel']),
                                'snelregideso' => !empty($f['snelregideso']),
                                'paie'         => !empty($f['paie']),
                              ];
                            }

                            // PageController::render() fournit déjà la valeur (boutique déjà
                            // chargée). Les autres points d'entrée du layout (InvoiceController)
                            // ne la fournissent pas : on retombe alors sur le modèle.
                            $extrasAllowed = !empty($data['shopHasExtrasAccess']);
                            if (!array_key_exists('shopHasExtrasAccess', $data)) {
                              $shopId = $_SESSION['shop_id'] ?? null;
                              if ($shopId) {
                                try {
                                  $extrasAllowed = (new \App\Models\Shop())->hasExtrasAccess($shopId);
                                } catch (\Throwable $e) {
                                  error_log('FEATURE_FLAGS extras error: ' . $e->getMessage());
                                  $extrasAllowed = false;
                                }
                              }
                            }

                            return array_merge($apiFlags, ['extras' => $extrasAllowed]);
                          })()) ?>;

    // ── Réglages d'impression du ticket (résolus CÔTÉ SERVEUR) ─────────
    // Injectés dans le HTML pour que l'impression n'ait AUCUNE requête
    // supplémentaire à faire (chemin critique : le caissier attend).
    //
    // `paperType`         : format de papier (80mm / 57mm / A4 / ...)
    // `receiptFontWeight` : épaisseur du texte du ticket (400/500/600/700)
    //                       Sur imprimante thermique, un texte fin est
    //                       rendu en trame de points (pâle, illisible).
    // `receiptPadding`    : espacement des articles, en mm, par format.
    //
    // ⚠️ Ces valeurs sont lues par `paper-type.js` AVANT tout fetch : le
    //    cache local est ainsi déjà rempli, et l'API ne sert plus que de
    //    repli pour les pages sans layout serveur (`/facture-client`).
    const PRINT_SETTINGS = <?= json_encode([
                              'paperType'         => $paperType ?? '80mm',
                              'receiptFontWeight' => $receiptFontWeight ?? [
                                '57mm' => 700,
                                '80mm' => 700,
                              ],
                              'receiptPadding'    => $receiptPadding ?? [
                                '57mm' => ['h' => 0, 'v' => 1],
                                '80mm' => ['h' => 0, 'v' => 1],
                              ],
                            ], JSON_UNESCAPED_SLASHES) ?>;
  </script>

  <!-- Réhydratation : poll le statut actif du shop côté serveur.
       Si le super_admin désactive la boutique en cours de session, l'utilisateur
       est automatiquement redirigé vers /logout?reason=shop_disabled. -->
  <script>
    (function() {
      // super_admin : pas de shop, on ne poll pas
      if (!CURRENT_USER || !CURRENT_USER.shopId) return;
      // Si on est déjà sur la page de login, inutile
      if (window.location.pathname === '/' || window.location.pathname === '/index.php') return;

      let lastCheckAt = 0;
      let isChecking = false;

      async function pollShopActive() {
        if (isChecking) return;
        isChecking = true;
        try {
          const res = await fetch(APP_URL + '/api/shops/check-active', {
            credentials: 'same-origin',
            cache: 'no-store',
          });
          if (res.status === 401 || res.status === 403) {
            // Session détruite côté serveur → redirection propre
            window.location.href = '/?reason=session_expired';
            return;
          }
          const data = await res.json();
          if (data && data.success === true && data.active === false) {
            // Boutique désactivée → on déconnecte
            window.location.href = '/logout?reason=shop_disabled';
          }
        } catch (e) {
          // Erreur réseau silencieuse : on ne déconnecte pas l'utilisateur
        } finally {
          isChecking = false;
        }
      }

      // Première vérification rapide (5s après chargement)
      setTimeout(pollShopActive, 5000);
      // Puis toutes les 30 secondes
      setInterval(pollShopActive, 30000);

      // Vérifier aussi au retour de focus sur l'onglet (l'utilisateur revient après une pause)
      document.addEventListener('visibilitychange', function() {
        if (!document.hidden) {
          pollShopActive();
        }
      });
    })();
  </script>
  <script src="/assets/js/service-bill-fetcher.js"></script>
  <script src="/assets/js/theme.js?v=1"></script>
  <!-- Marque OSAT : numéro de support affiché sous « Powered By Osat ».
       Doit être chargé AVANT app.js / recharges.js / paper-type.js, qui
       lisent `window.OsatBranding`. -->
  <script src="/assets/js/osat-branding.js?v=999"></script>
  <!-- Nomenclature FACNO des groupes de taxation (A..S) : source unique
       `App\Core\TaxGroups` → `window.TAX_GROUPS` → `window.OsatTaxGroups`.
       Doit précéder app.js / recharges.js / hotel-facturation.js, qui la
       lisent pour ventiler le HT / la TVA / la TS des factures. -->
  <?php include_once dirname(__DIR__) . '/partials/tax-groups.php'; ?>
  <!-- PWA -->
  <link rel="manifest" href="/manifest.json">
  <meta name="theme-color" content="#1a1e64">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <script>
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', function() {
        navigator.serviceWorker
          .register('/sw.js', {
            scope: '/'
          })
          .then(function(registration) {
            console.log('[PWA] Service Worker registered, scope:', registration.scope);
            // Forcer la prise en compte d'une nouvelle version
            registration.addEventListener('updatefound', function() {
              const newWorker = registration.installing;
              if (!newWorker) return;
              newWorker.addEventListener('statechange', function() {
                if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                  console.log('[PWA] Nouvelle version disponible, activation…');
                  newWorker.postMessage('SKIP_WAITING');
                }
              });
            });
          })
          .catch(function(err) {
            console.error('[PWA] Service Worker registration failed:', err);
          });
      });
    }
  </script>
</head>

<body>
  <!-- Main App -->
  <div id="main-app" class="main-app">
    <!-- Mobile Header -->
    <header class="mobile-header">
      <button id="menu-toggle" class="menu-toggle">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <line x1="3" y1="12" x2="21" y2="12"></line>
          <line x1="3" y1="6" x2="21" y2="6"></line>
          <line x1="3" y1="18" x2="21" y2="18"></line>
        </svg>
      </button>
      <?php $headerTitleName = ($_SESSION['role'] ?? '') === 'super_admin' ? ($companyName ?? ($companyInfo['name'] ?? ($storeName ?? 'Mon Magasin'))) : ($storeName ?? 'Mon Magasin'); ?>
      <h1 id="mobile-store-name"><?= htmlspecialchars($headerTitleName) ?></h1>

      <div style="display:flex;align-items:center;gap:8px">
        <a href="#" id="mobile-notif-bell" class="notif-bell-trigger" style="position:relative;color:inherit;text-decoration:none" title="Notifications">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
            <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
          </svg>
          <span class="notif-badge" id="notif-badge-mobile" style="<?= (empty($unreadNotifications) || $unreadNotifications <= 0) ? 'display:none' : '' ?>"><?= $unreadNotifications ?? 0 ?></span>
        </a>
        <!-- Notification Dropdown -->
        <div id="notif-dropdown" class="notif-dropdown" style="display:none">
          <div class="notif-dropdown-header">
            <strong>Notifications</strong>
            <a href="#" id="notif-mark-all">Tout marquer lu</a>
          </div>
          <div id="notif-dropdown-list" class="notif-dropdown-list">
            <div class="notif-empty">Aucune notification</div>
          </div>
        </div>
      </div>
    </header>

    <!-- Sidebar -->
    <aside id="sidebar" class="sidebar">
      <div class="sidebar-header">
        <div class="sidebar-logo">
          <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
            <line x1="8" y1="21" x2="16" y2="21"></line>
            <line x1="12" y1="17" x2="12" y2="21"></line>
          </svg>
        </div>
        <?php
        $role = $_SESSION['role'] ?? '';
        if ($role === 'super_admin') {
          // Utiliser exactement la même requête que dans le header/login (companyName / companyInfo / storeName)
          $sidebarStoreName = ($companyName ?? ($companyInfo['name'] ?? ($storeName ?? 'Mon Magasin')));
        } else {
          $sidebarStoreName = ($storeName ?? 'Mon Magasin');
        }
        ?>
        <span id="sidebar-store-name"><?= htmlspecialchars($sidebarStoreName) ?></span>

        <button id="close-sidebar" class="close-sidebar">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <line x1="18" y1="6" x2="6" y2="18"></line>
            <line x1="6" y1="6" x2="18" y2="18"></line>
          </svg>
        </button>
      </div>

      <nav class="sidebar-nav">
        <?php $currentPage = $page ?? 'dashboard'; ?>
        <?php
        // ── Droits d'accès aux modules du POS (par utilisateur) ─────────
        // Colonnes `utilisateurs.acces_*` (migrations 2026_11_14 / 2026_11_15),
        // réglées depuis /hotel/roles.
        //
        // Les liens sont MASQUÉS quand le droit est refusé : règle du projet —
        // l'utilisateur ne doit jamais cliquer sur un lien visible qui ne
        // peut aboutir qu'à une redirection (cf. PageController).
        //
        // Les valeurs sont fournies par PageController::render() (source de
        // vérité). Les autres points d'entrée du layout (InvoiceController)
        // ne les fournissent pas : on retombe alors sur le modèle.
        $moduleAccess = [];
        if (isset($data['moduleAccess']) && is_array($data['moduleAccess'])) {
          $moduleAccess = $data['moduleAccess'];
        } else {
          try {
            foreach (array_keys(\App\Models\User::MODULES_ACCES) as $_m) {
              $moduleAccess[$_m] = (new \App\Models\User())->canAccessModule($_m);
            }
          } catch (\Throwable $e) {
            error_log('Sidebar moduleAccess error: ' . $e->getMessage());
            // En cas d'erreur : on masque tous les modules (fail-closed).
            $moduleAccess = array_fill_keys(array_keys(\App\Models\User::MODULES_ACCES), false);
          }
        }
        // Raccourci historique (conservé pour compatibilité).
        $canCaisse = $moduleAccess['caisse'] ?? false;

        // ── Politique d'accès aux pages (super_admin) ────────────────────
        // La carte de visibilité vient de PageController::render() (source de
        // vérité, identique à la garde backend). Les points d'entrée qui
        // n'appellent pas render() retombent sur un repli FAIL-CLOSED : sans
        // carte, aucune page configurable n'est proposée.
        $pageVisibility = [];
        if (isset($data['pageVisibility']) && is_array($data['pageVisibility'])) {
          $pageVisibility = $data['pageVisibility'];
        } else {
          try {
            $policyService = new \App\Services\UserPageAccessService();
            $policyUserId = (int)($_SESSION['user_id'] ?? 0);
            if ($policyUserId > 0) {
              // La carte est calculée depuis les blocages INDIVIDUELS de
              // l'utilisateur. Le super_admin n'est jamais bloqué et
              // l'utilisateur inconnu est fail-closed : le service s'en charge.
              $pageVisibility = $policyService->getVisibilityMap($policyUserId);
            } else {
              // Pas de session : l'authentification reste prioritaire.
              $pageVisibility = array_fill_keys(
                array_keys($policyService::getCatalog()),
                true
              );
            }
          } catch (\Throwable $e) {
            error_log('Sidebar pageVisibility error: ' . $e->getMessage());
            // Fail-closed : on masque toutes les pages configurables.
            $pageVisibility = array_fill_keys(
              array_keys(\App\Services\UserPageAccessService::getCatalog()),
              false
            );
          }
        }
        ?>
        <?php if ($pageVisibility['dashboard'] ?? true): ?>
          <a href="/dashboard" class="nav-item <?= $currentPage == 'dashboard' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="3" y="3" width="7" height="7"></rect>
              <rect x="14" y="3" width="7" height="7"></rect>
              <rect x="14" y="14" width="7" height="7"></rect>
              <rect x="3" y="14" width="7" height="7"></rect>
            </svg>
            <span>Tableau de bord</span>
          </a>
        <?php endif; ?>
        <?php if ($canCaisse && ($pageVisibility['caisse'] ?? false)): ?>
          <a href="/caisse" class="nav-item <?= $currentPage == 'caisse' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <line x1="12" y1="1" x2="12" y2="23"></line>
              <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
            </svg>
            <span><?= htmlspecialchars($serviceType ?? 'Caisse') ?></span>
          </a>
        <?php endif; ?>

        <?php
        // Module Hôtel — sous-menu dropdown visible dès qu'un user a un accès hôtel.
        // 2026-10-15 : refonte — chaque item est filtré par rôle effectif.
        // Rôles effectif = "résolu" par PageController::resolveHotelRole() :
        //   - super_admin (rôle app)  → super_admin  (accès total à toutes les sous-pages)
        //   - admin (rôle app)        → manager      (auto, sans assignation explicite)
        //   - vendeur + hotel_role    → manager | receptionniste | gouvernante | aucun
        // Permissions des sous-pages :
        //   - Tableau de bord : super_admin, admin (=manager), manager explicite
        //   - Calendrier     : super_admin, admin (=manager), manager explicite
        //   - Réception      : super_admin, admin, manager, réceptionniste
        //   - Étages         : super_admin, admin, manager, réceptionniste, gouvernante
        //   - Chambres       : tous les rôles hôtel (même gouvernante peut consulter)
        //   - Gestion rôles  : super_admin, admin (=manager), manager explicite
        $appRole = $_SESSION['role'] ?? '';
        $hotelRole = $_SESSION['hotel_role'] ?? null;

        // Rôle effectif (mêmes règles que PageController::resolveHotelRole)
        if ($appRole === 'super_admin') {
          $effectiveHotelRole = 'super_admin';
        } elseif ($appRole === 'admin') {
          $effectiveHotelRole = 'manager';
        } elseif (in_array($hotelRole, ['manager', 'receptionniste', 'gouvernante'], true)) {
          $effectiveHotelRole = $hotelRole;
        } else {
          $effectiveHotelRole = 'aucun';
        }

        $showHotel = ($effectiveHotelRole !== 'aucun');

        // BUG FIX 2026-10-20 — masquage du module Hôtel quand le flag API
        // `hotel` est faux/absent. Sans ce check, un admin + hotel_role=manager
        // voyait le menu Hôtel, cliquait, et tombait sur une page 403
        // (requireHotelApiAccess → canAccessHotel() strict).
        // Même logique de lecture du cache que $showPayroll / $showRecharges
        // (voir plus bas) : on lit directement $_SESSION['feature_access_cache'].
        $hotelFeatureOk = false;
        $featureCacheHotel = $_SESSION['feature_access_cache'] ?? null;
        if (
          $featureCacheHotel !== null
          && isset($featureCacheHotel['expires_at'])
          && $featureCacheHotel['expires_at'] > time()
        ) {
          $hotelFeatureOk = !empty($featureCacheHotel['flags']['hotel']);
        }
        // Le menu Hôtel (et son dropdown) n'est rendu que si :
        //   1. l'utilisateur a un rôle hôtel effectif, ET
        //   2. le flag API `hotel` est vrai (abonnement actif)
        $showHotel = ($effectiveHotelRole !== 'aucun') && $hotelFeatureOk;

        // Permissions par sous-page (alignées sur PageController::requireHotelAccess)
        //
        // La politique d'accès aux pages (super_admin) s'AJOUTE à ces
        // permissions métier : une sous-page masquée pour l'audience de
        // l'utilisateur n'est plus proposée, même si son rôle l'autorise.
        $canDashboard = in_array($effectiveHotelRole, ['super_admin', 'manager'], true)
          && ($pageVisibility['hotel_tableau_bord'] ?? false);
        $canCalendar  = in_array($effectiveHotelRole, ['super_admin', 'manager'], true)
          && ($pageVisibility['hotel_calendrier'] ?? false);
        $canReception = in_array($effectiveHotelRole, ['super_admin', 'manager', 'receptionniste'], true)
          && ($pageVisibility['hotel_reception'] ?? false);
        $canReservations = in_array($effectiveHotelRole, ['super_admin', 'manager', 'receptionniste'], true)
          && ($pageVisibility['hotel_reservations'] ?? false);
        $canEtages    = in_array($effectiveHotelRole, ['super_admin', 'manager', 'receptionniste', 'gouvernante'], true)
          && ($pageVisibility['hotel_etages'] ?? false);
        $canChambres  = $showHotel && ($pageVisibility['hotel_chambres'] ?? false); // tous rôles hôtel
        $canGuests    = $showHotel && ($pageVisibility['hotel_guests'] ?? false); // tous rôles hôtel
        $canManageRoles = in_array($effectiveHotelRole, ['super_admin', 'manager'], true)
          && ($pageVisibility['hotel_roles'] ?? false);

        $currentPage = $currentPage ?? '';
        $isHotelPage = str_starts_with($currentPage, 'hotel');
        ?>

        <?php if ($showHotel): ?>
          <div class="nav-dropdown <?= $isHotelPage ? 'open' : '' ?>" id="hotel-dropdown">
            <button type="button" class="nav-item nav-dropdown-trigger <?= $isHotelPage ? 'active' : '' ?>" aria-haspopup="true" aria-expanded="false">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M3 21V8l9-5 9 5v13"></path>
                <path d="M9 21V12h6v9"></path>
                <line x1="3" y1="21" x2="21" y1="21"></line>
              </svg>
              <span>Hôtel</span>
              <svg class="nav-dropdown-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="6 9 12 15 18 9"></polyline>
              </svg>
            </button>
            <div class="nav-dropdown-menu" role="menu">
              <?php if ($canDashboard): ?>
                <a href="/hotel/tableau-bord" class="nav-dropdown-item <?= $currentPage === 'hotel-tableau-bord' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="3" width="7" height="7"></rect>
                    <rect x="14" y="3" width="7" height="7"></rect>
                    <rect x="14" y="14" width="7" height="7"></rect>
                    <rect x="3" y="14" width="7" height="7"></rect>
                  </svg>
                  <span>Tableau de bord</span>
                </a>
              <?php endif; ?>

              <?php if ($canCalendar): ?>
                <a href="/hotel/calendrier" class="nav-dropdown-item <?= $currentPage === 'hotel-calendrier' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                    <line x1="16" y1="2" x2="16" y1="6"></line>
                    <line x1="8" y1="2" x2="8" y1="6"></line>
                    <line x1="3" y1="10" x2="21" y1="10"></line>
                  </svg>
                  <span>Calendrier</span>
                </a>
              <?php endif; ?>

              <?php if ($canReservations): ?>
                <a href="/hotel/reservations" class="nav-dropdown-item <?= $currentPage === 'hotel-reservations' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                    <line x1="16" y1="2" x2="16" y1="6"></line>
                    <line x1="8" y1="2" x2="8" y1="6"></line>
                    <line x1="3" y1="10" x2="21" y1="10"></line>
                    <path d="M8 14h2M8 18h2M14 14h2M14 18h2"></path>
                  </svg>
                  <span>Réservations</span>
                </a>
              <?php endif; ?>

              <?php if ($canReception): ?>
                <a href="/hotel/reception" class="nav-dropdown-item <?= $currentPage === 'hotel-reception' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                    <polyline points="9 22 9 12 15 12 15 22"></polyline>
                  </svg>
                  <span>Réception</span>
                </a>
              <?php endif; ?>

              <?php if ($canEtages): ?>
                <a href="/hotel/etages" class="nav-dropdown-item <?= $currentPage === 'hotel-etages' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="3" width="18" height="18" rx="2"></rect>
                    <line x1="3" y1="9" x2="21" y1="9"></line>
                    <line x1="3" y1="15" x2="21" y1="15"></line>
                    <line x1="9" y1="3" x2="9" y1="21"></line>
                    <line x1="15" y1="3" x2="15" y1="21"></line>
                  </svg>
                  <span>Étages (Housekeeping)</span>
                </a>
              <?php endif; ?>

              <?php if ($canChambres): ?>
                <a href="/hotel/chambres" class="nav-dropdown-item <?= $currentPage === 'hotel-chambres' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M2 17v-5a3 3 0 0 1 3-3h14a3 3 0 0 1 3 3v5"></path>
                    <path d="M2 17h20"></path>
                    <path d="M6 9V5a3 3 0 0 1 3-3h6a3 3 0 0 1 3 3v4"></path>
                    <circle cx="12" cy="13" r="1.5"></circle>
                  </svg>
                  <span>Chambres</span>
                </a>
              <?php endif; ?>

              <?php if ($canGuests): ?>
                <a href="/hotel/guests" class="nav-dropdown-item <?= $currentPage === 'hotel-guests' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                    <circle cx="8.5" cy="7" r="4"></circle>
                    <path d="M20 8v6"></path>
                    <path d="M23 11h-6"></path>
                  </svg>
                  <span>Guests</span>
                </a>
              <?php endif; ?>

              <?php if ($canManageRoles): ?>
                <a href="/hotel/roles" class="nav-dropdown-item <?= $currentPage === 'hotel-roles' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                    <circle cx="8.5" cy="7" r="4"></circle>
                    <path d="M20 8v6"></path>
                    <path d="M23 11h-6"></path>
                  </svg>
                  <span>Gestion des rôles</span>
                </a>
              <?php endif; ?>

              <?php
              // Les pages bloquées par utilisateur se gèrent depuis
              // /hotel/roles (colonne « Pages bloquées »), pas depuis un
              // écran dédié : le blocage est INDIVIDUEL, donc il se règle
              // sur la fiche de l'utilisateur concerné.
              ?>
            </div>
          </div>
        <?php endif; ?>
        <?php
        $showRecharges = false;
        $rechargeCache = $_SESSION['recharge_access_cache'] ?? null;
        if ($rechargeCache !== null && isset($rechargeCache['expires_at']) && $rechargeCache['expires_at'] > time()) {
          $showRecharges = (bool) $rechargeCache['granted'];
        }
        ?>
        <?php if ($showRecharges): ?>
          <a href="/recharges" class="nav-item <?= $currentPage == 'recharges' ? 'active' : '' ?>">
            <div class="nav-icon-split">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"></path>
              </svg>
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"></path>
              </svg>
            </div>
            <span>ELECTRICITE/EAU</span>
          </a>
        <?php endif; ?>

        <?php
        // Module Pressing — visible UNIQUEMENT si :
        //   1. le flag API `pressing` est actif (abonnement OSAT), ET
        //   2. l'utilisateur a le droit d'accès au module
        //      (`utilisateurs.acces_pressing`).
        // Les deux conditions s'ajoutent : le flag dit « la boutique a
        // souscrit », le droit dit « CET utilisateur a le droit ».
        // Même logique de lecture du cache que $showHotel : on lit
        // directement $_SESSION['feature_access_cache'] pour ne pas
        // déclencher un appel réseau dans le header.
        $pressingAccess = false;
        $featureCachePressing = $_SESSION['feature_access_cache'] ?? null;
        if (
          $featureCachePressing !== null
          && isset($featureCachePressing['expires_at'])
          && $featureCachePressing['expires_at'] > time()
        ) {
          $pressingAccess = !empty($featureCachePressing['flags']['pressing']);
        }
        ?>
        <?php if ($pressingAccess && ($moduleAccess['pressing'] ?? false) && ($pageVisibility['pressing'] ?? false)): ?>
          <a href="/pressing" class="nav-item <?= $currentPage == 'pressing' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="6" cy="6" r="3"></circle>
              <circle cx="6" cy="18" r="3"></circle>
              <line x1="20" y1="4" x2="8.12" y2="15.88"></line>
              <line x1="14.47" y1="14.48" x2="20" y2="20"></line>
              <line x1="8.12" y1="8.12" x2="12" y2="12"></line>
            </svg>
            <span>Pressing</span>
          </a>
        <?php endif; ?>
        <?php if (($moduleAccess['produits'] ?? false) && ($pageVisibility['produits'] ?? false)): ?>
          <a href="/produits" class="nav-item <?= $currentPage == 'produits' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path>
              <line x1="3" y1="6" x2="21" y2="6"></line>
              <path d="M16 10a4 4 0 0 1-8 0"></path>
            </svg>
            <span>Produits</span>
          </a>
          <?php /* Page des lots — même droit d'accès que « Produits ». */ ?>
          <!-- <a href="/produits/lots" class="nav-item <?= $currentPage == 'produits-lots' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="3" y="7" width="18" height="13" rx="2"></rect>
              <path d="M3 11h18"></path>
              <path d="M7 7V5a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v2"></path>
            </svg>
            <span>Lots</span>
          </a> -->
        <?php endif; ?>

        <?php if (($moduleAccess['analytics'] ?? false) && ($pageVisibility['analytics'] ?? false)): ?>
          <a href="/analytics" class="nav-item <?= $currentPage == 'analytics' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M3 3v18h18"></path>
              <path d="M18.7 8l-5.1 5.2-2.8-2.7L7 14.3"></path>
            </svg>
            <span>Analytics</span>
          </a>
        <?php endif; ?>

        <?php /* Fidélité — réserve aux administrateurs (comme « Utilisateurs »).
                 La visibilité respecte la politique d'accès aux pages : le
                 super_admin peut bloquer la page pour un admin précis, et le
                 lien doit alors disparaître (règle du projet : pas de lien
                 visible qui ne peut aboutir qu'à une redirection).

                 ⚠️ Fallback RESTRICTIF (`?? false`) : c'est la convention des
                 autres pages de la sidebar (rapports, categories, parametres).
                 Un `?? true` laisserait le lien visible pour un utilisateur
                 dont la page est bloquée. */ ?>
        <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin']) && ($pageVisibility['fidelite'] ?? false)): ?>
          <a href="/fidelite" class="nav-item <?= $currentPage == 'fidelite' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="8" r="6"></circle>
              <path d="M9.5 13.5L8 21l4-2 4 2-1.5-7.5"></path>
            </svg>
            <span>Fidélité</span>
          </a>
        <?php endif; ?>

        <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin']) && ($pageVisibility['utilisateurs'] ?? false)): ?>
          <a href="/utilisateurs" class="nav-item <?= $currentPage == 'utilisateurs' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
              <circle cx="9" cy="7" r="4"></circle>
              <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
              <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
            </svg>
            <span>Utilisateurs</span>
          </a>
        <?php endif; ?>

        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'super_admin'): ?>
          <a href="/otp-codes" class="nav-item <?= $currentPage == 'otp-codes' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
            <span>Codes OTP</span>
          </a>
        <?php endif; ?>

        <?php if (($moduleAccess['historique'] ?? false) && ($pageVisibility['historique'] ?? false)): ?>
          <a href="/historique" class="nav-item <?= $currentPage == 'historique' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="10"></circle>
              <polyline points="12 6 12 12 16 14"></polyline>
            </svg>
            <span>Historique</span>
          </a>
        <?php endif; ?>

        <?php if ($pageVisibility['rapports'] ?? false): ?>
          <a href="/rapports" class="nav-item <?= $currentPage == 'rapports' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
              <polyline points="14 2 14 8 20 8"></polyline>
              <line x1="16" y1="13" x2="8" y2="13"></line>
              <line x1="16" y1="17" x2="8" y2="17"></line>
            </svg>
            <span>Rapports</span>
          </a>
        <?php endif; ?>

        <?php
        // Module Paie — visible UNIQUEMENT si :
        //   1. le flag API `paie` est actif (abonnement OSAT), ET
        //   2. l'utilisateur a le droit d'accès au module
        //      (`utilisateurs.acces_paie`).
        $showPayroll = false;
        $featureCache = $_SESSION['feature_access_cache'] ?? null;
        if ($featureCache !== null && isset($featureCache['expires_at']) && $featureCache['expires_at'] > time()) {
          $showPayroll = isset($featureCache['flags']['paie']) && $featureCache['flags']['paie'];
        }
        $canPayroll = $showPayroll
          && ($moduleAccess['paie'] ?? false)
          && ($pageVisibility['paie'] ?? false);
        ?>
        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'vendeur' && $canPayroll): ?>
          <a href="/payroll/mypayslips" class="nav-item <?= $currentPage == 'payroll' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
              <polyline points="14 2 14 8 20 8"></polyline>
              <line x1="16" y1="13" x2="8" y2="13"></line>
              <line x1="16" y1="17" x2="8" y2="17"></line>
              <polyline points="10 9 9 9 8 9"></polyline>
            </svg>
            <span>Mes bulletins</span>
          </a>
        <?php endif; ?>

        <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'])): ?>
          <?php if ($pageVisibility['categories'] ?? false): ?>
            <a href="/categories" class="nav-item <?= $currentPage == 'categories' ? 'active' : '' ?>">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M4 6h16M4 10h16M4 14h7M4 18h10"></path>
              </svg>
              <span>Categories</span>
            </a>
          <?php endif; ?>
          <?php if (($storeHomologation ?? true) && ($pageVisibility['taxes'] ?? false)): ?>
            <a href="/taxes" class="nav-item <?= $currentPage == 'taxes' ? 'active' : '' ?>">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="19" y1="5" x2="5" y2="19"></line>
                <circle cx="6.5" cy="6.5" r="2.5"></circle>
                <circle cx="17.5" cy="17.5" r="2.5"></circle>
              </svg>
              <span>Taxes</span>
            </a>
          <?php endif; ?>
          <?php if ($showPayroll && ($pageVisibility['paie'] ?? false)): ?>
            <?php
            // Module Paie — sous-menu dropdown, sur le modèle du module Hôtel.
            //
            // `$currentPage` vaut 'payroll' sur TOUTES les pages du module :
            // c'est `$payrollView` (transmise par PageController) qui permet de
            // distinguer les sous-pages.
            //
            // ⚠️ Sur une page NON paie, $payrollView doit rester VIDE : sinon le
            // lien « Tableau de bord » serait marqué actif, ce qui ferait
            // s'ouvrir le dropdown tout seul sur toutes les pages.
            $isPayrollPage = $currentPage === 'payroll';
            $payrollView = $isPayrollPage ? ($payrollView ?? 'index') : '';
            ?>

            <div class="nav-dropdown <?= $isPayrollPage ? 'open' : '' ?>" id="payroll-dropdown">
              <button type="button" class="nav-item nav-dropdown-trigger <?= $isPayrollPage ? 'active' : '' ?>" aria-haspopup="true" aria-expanded="false">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <rect x="2" y="7" width="20" height="14" rx="2" ry="2"></rect>
                  <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"></path>
                </svg>
                <span>Paie</span>
                <svg class="nav-dropdown-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
              </button>
              <div class="nav-dropdown-menu" role="menu">

                <a href="/payroll" class="nav-dropdown-item <?= $payrollView === 'index' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="3" width="7" height="7"></rect>
                    <rect x="14" y="3" width="7" height="7"></rect>
                    <rect x="14" y="14" width="7" height="7"></rect>
                    <rect x="3" y="14" width="7" height="7"></rect>
                  </svg>
                  <span>Tableau de bord</span>
                </a>

                <a href="/payroll/employees" class="nav-dropdown-item <?= $payrollView === 'employees' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                    <circle cx="8.5" cy="7" r="4"></circle>
                    <path d="M20 8v6"></path>
                    <path d="M23 11h-6"></path>
                  </svg>
                  <span>Employés</span>
                </a>

                <a href="/payroll/contracts" class="nav-dropdown-item <?= $payrollView === 'contracts' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                    <polyline points="10 9 9 9 8 9"></polyline>
                  </svg>
                  <span>Contrats</span>
                </a>

                <a href="/payroll/periods" class="nav-dropdown-item <?= $payrollView === 'periods' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                    <line x1="16" y1="2" x2="16" y2="6"></line>
                    <line x1="8" y1="2" x2="8" y2="6"></line>
                    <line x1="3" y1="10" x2="21" y2="10"></line>
                  </svg>
                  <span>Périodes</span>
                </a>

                <a href="/payroll/attendance" class="nav-dropdown-item <?= $payrollView === 'attendance' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline>
                    <polyline points="17 6 23 6 23 12"></polyline>
                  </svg>
                  <span>Présences</span>
                </a>

                <a href="/payroll/payslips" class="nav-dropdown-item <?= $payrollView === 'payslips' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                    <polyline points="10 9 9 9 8 9"></polyline>
                  </svg>
                  <span>Bulletins</span>
                </a>

                <a href="/payroll/payments" class="nav-dropdown-item <?= $payrollView === 'payments' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
                    <line x1="1" y1="10" x2="23" y2="10"></line>
                  </svg>
                  <span>Paiements</span>
                </a>

                <a href="/payroll/reports" class="nav-dropdown-item <?= $payrollView === 'reports' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="20" x2="18" y2="10"></line>
                    <line x1="12" y1="20" x2="12" y2="4"></line>
                    <line x1="6" y1="20" x2="6" y2="14"></line>
                  </svg>
                  <span>Rapports</span>
                </a>

                <a href="/payroll/settings" class="nav-dropdown-item <?= $payrollView === 'settings' ? 'active' : '' ?>" role="menuitem">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="3"></circle>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A2 2 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                  </svg>
                  <span>Paramètres paie</span>
                </a>
              </div>
            </div>
          <?php endif; ?>
          <?php if ($pageVisibility['parametres'] ?? false): ?>
            <a href="/parametres" class="nav-item <?= $currentPage == 'parametres' ? 'active' : '' ?>">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="3"></circle>
                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
              </svg>
              <span>Parametres</span>
            </a>
          <?php endif; ?>
        <?php endif; ?>

        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'super_admin'): ?>
          <a href="/shops" class="nav-item <?= $currentPage == 'shops' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
              <polyline points="9 22 9 12 15 12 15 22"></polyline>
            </svg>
            <span>Boutiques</span>
          </a>

          <!-- Pages bloquées (super_admin) : retirer l'accès à une page à un
               utilisateur précis. Ce lien n'est JAMAIS soumis à une
               restriction de page : c'est l'outil qui administre la
               politique. -->
          <a href="/pages-bloquees" id="pages-bloquees-link" class="nav-item <?= $currentPage == 'pages-bloquees' ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
              <circle cx="12" cy="12" r="3"></circle>
              <line x1="19" y1="5" x2="5" y2="19"></line>
            </svg>
            <span>Pages bloquées</span>
          </a>
        <?php endif; ?>
      </nav>

      <div class="sidebar-footer">
        <a href="/mon-profil" class="user-info" style="text-decoration:none;color:inherit;cursor:pointer" title="Mon profil">
          <?php if (!empty($currentUserProfileImage)): ?>
            <img src="<?= htmlspecialchars($currentUserProfileImage) ?>" alt="Profile" style="width: 40px; height: 40px; border-radius: 50%; object-fit: cover; border: 2px solid var(--border);">
          <?php else: ?>
            <div class="user-avatar" id="user-avatar"><?= substr(htmlspecialchars($_SESSION['nom_complet'] ?? 'U'), 0, 1) ?></div>
          <?php endif; ?>
          <div class="user-details">
            <span class="user-name" id="user-name"><?= htmlspecialchars($_SESSION['nom_complet'] ?? '') ?></span>
            <span class="user-role" id="user-role"><?php
                                                    $r = $_SESSION['role'] ?? '';
                                                    echo $r === 'super_admin' ? 'Super Admin' : ($r === 'admin' ? 'Administrateur' : 'Vendeur');
                                                    ?></span>
          </div>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-left:auto;opacity:.5">
            <polyline points="9 18 15 12 9 6"></polyline>
          </svg>
        </a>
        <a href="/logout" class="btn btn-logout" style="text-decoration: none; display: flex; align-items: center;">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
            <polyline points="16 17 21 12 16 7"></polyline>
            <line x1="21" y1="12" x2="9" y2="12"></line>
          </svg>
          <span>Deconnexion</span>
        </a>
      </div>
    </aside>

    <!-- Overlay for mobile -->
    <div id="sidebar-overlay" class="sidebar-overlay"></div>

    <!-- Main Content -->
    <main class="main-content">

      <style>
        .nav-icon-split {
          display: flex;
          align-items: center;
          gap: 4px;
        }

        .notif-badge {
          position: absolute;
          top: -6px;
          right: -6px;
          background: #e53e3e;
          color: #fff;
          font-size: .65rem;
          font-weight: 700;
          min-width: 16px;
          height: 16px;
          line-height: 16px;
          text-align: center;
          border-radius: 50%;
          padding: 0 4px;
        }

        .notif-dropdown {
          position: absolute;
          top: 48px;
          right: 8px;
          width: 340px;
          max-height: 420px;
          background: var(--card-bg, #fff);
          border-radius: 12px;
          box-shadow: 0 8px 32px rgba(0, 0, 0, .18);
          z-index: 9999;
          overflow: hidden;
          border: 1px solid var(--border, #e2e8f0);
        }

        .notif-dropdown-header {
          display: flex;
          justify-content: space-between;
          align-items: center;
          padding: 12px 16px;
          border-bottom: 1px solid var(--border, #e2e8f0);
          font-size: .85rem;
        }

        .notif-dropdown-header a {
          font-size: .75rem;
          color: var(--primary, #0B5E88);
          text-decoration: none;
        }

        .notif-dropdown-list {
          max-height: 350px;
          overflow-y: auto;
        }

        .notif-item {
          padding: 10px 16px;
          border-bottom: 1px solid var(--border, #f1f5f9);
          cursor: pointer;
          transition: background .15s;
          font-size: .82rem;
        }

        .notif-item:hover {
          background: var(--hover-bg, #f8fafc);
        }

        .notif-item.unread {
          background: rgba(11, 94, 136, .05);
        }

        .notif-item .notif-title {
          font-weight: 600;
          margin-bottom: 2px;
        }

        .notif-item .notif-msg {
          color: var(--muted, #64748b);
          font-size: .78rem;
        }

        .notif-item .notif-time {
          color: var(--muted, #94a3b8);
          font-size: .7rem;
          margin-top: 2px;
        }

        .notif-empty {
          padding: 24px;
          text-align: center;
          color: var(--muted, #94a3b8);
          font-size: .85rem;
        }

        /* Dropdown Hôtel — menu déroulant des sous-pages selon le rôle */
        .nav-dropdown {
          position: relative;
        }

        .nav-dropdown-trigger {
          width: 100%;
          background: transparent;
          border: 0;
          cursor: pointer;
          color: inherit;
          font: inherit;
          text-align: left;
          /* padding hérité de .nav-item (.75rem 1rem) pour rester
                     aligné avec les autres options de la sidebar. */
        }

        .nav-dropdown-caret {
          margin-left: auto;
          transition: transform .2s;
          flex-shrink: 0;
        }

        .nav-dropdown.open .nav-dropdown-caret {
          transform: rotate(180deg);
        }

        .nav-dropdown-menu {
          display: flex;
          flex-direction: column;
          gap: 2px;
          margin-top: 0;
          margin-left: 12px;
          padding-left: 14px;
          border-left: 2px solid var(--border, #e2e8f0);
          overflow: hidden;
          max-height: 0;
          opacity: 0;
          transform: translateY(-6px);
          pointer-events: none;
          transition:
            max-height .35s ease,
            opacity .2s ease,
            transform .2s ease,
            margin-top .2s ease;
        }

        .nav-dropdown.open .nav-dropdown-menu {
          max-height: 600px;
          opacity: 1;
          transform: translateY(0);
          margin-top: 4px;
          pointer-events: auto;
        }

        .nav-dropdown-item {
          display: flex;
          align-items: center;
          gap: 10px;
          padding: .55rem .75rem;
          border-radius: 8px;
          color: var(--text, inherit);
          text-decoration: none;
          font-size: .85rem;
          transition: background .15s;
        }

        .nav-dropdown-item:hover {
          background: var(--hover-bg, rgba(0, 0, 0, .05));
        }

        .nav-dropdown-item.active {
          background: var(--primary-tint, rgba(11, 94, 136, .08));
          color: var(--primary, #0B5E88);
          font-weight: 600;
        }

        .nav-dropdown-item svg {
          flex-shrink: 0;
        }
      </style>

      <script>
        // Dropdowns de la sidebar (Hôtel, Paie).
        // Le même comportement est appliqué à chaque bloc : ouverture au clic,
        // fermeture au clic extérieur ou à la touche Escape, et ouverture
        // automatique quand une sous-page de ce module est active.
        document.querySelectorAll('.nav-dropdown').forEach(function(dropdown) {
          const trigger = dropdown.querySelector('.nav-dropdown-trigger');
          if (!trigger) return;

          function setOpen(open) {
            dropdown.classList.toggle('open', open);
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
          }

          trigger.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            setOpen(!dropdown.classList.contains('open'));
          });

          // Auto-ouvre si on est sur une sous-page du module
          if (dropdown.querySelector('.nav-dropdown-item.active')) {
            setOpen(true);
          }

          // Fermer en cliquant ailleurs
          document.addEventListener('click', function(e) {
            if (!dropdown.contains(e.target)) setOpen(false);
          });
          // Fermer avec Escape
          document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') setOpen(false);
          });
        });
      </script>

      <script>
        (function() {
          const badge = document.getElementById('notif-badge-mobile');
          const dropdown = document.getElementById('notif-dropdown');
          const listEl = document.getElementById('notif-dropdown-list');
          const markAllBtn = document.getElementById('notif-mark-all');
          let dropdownOpen = false;

          // Toggle dropdown
          document.querySelectorAll('.notif-bell-trigger').forEach(bell => {
            bell.addEventListener('click', function(e) {
              e.preventDefault();
              e.stopPropagation();
              dropdownOpen = !dropdownOpen;
              dropdown.style.display = dropdownOpen ? 'block' : 'none';
              if (dropdownOpen) loadNotifications();
            });
          });

          // Close on outside click
          document.addEventListener('click', function(e) {
            if (dropdownOpen && !dropdown.contains(e.target) && !e.target.closest('.notif-bell-trigger')) {
              dropdownOpen = false;
              dropdown.style.display = 'none';
            }
          });

          // Load notifications
          async function loadNotifications() {
            try {
              const res = await fetch(APP_URL + '/api/notifications');
              const data = await res.json();
              const notifs = data.data || data || [];
              if (!Array.isArray(notifs) || notifs.length === 0) {
                listEl.innerHTML = '<div class="notif-empty">Aucune notification</div>';
                return;
              }
              listEl.innerHTML = notifs.slice(0, 15).map(n => `
              <div class="notif-item ${n.is_read ? '' : 'unread'}" data-id="${n.id}">
                <div class="notif-title">${escHtml(n.title)}</div>
                <div class="notif-msg">${escHtml(n.message)}</div>
                <div class="notif-time">${timeAgo(n.created_at)}</div>
              </div>
            `).join('');
              // Click to mark read
              listEl.querySelectorAll('.notif-item.unread').forEach(el => {
                el.addEventListener('click', async () => {
                  await fetch(APP_URL + '/api/notifications/read/' + el.dataset.id, {
                    method: 'POST'
                  });
                  el.classList.remove('unread');
                  pollUnread();
                });
              });
            } catch (e) {
              console.error('Notif load error', e);
            }
          }

          // Mark all read
          if (markAllBtn) {
            markAllBtn.addEventListener('click', async function(e) {
              e.preventDefault();
              await fetch(APP_URL + '/api/notifications/read-all', {
                method: 'POST'
              });
              listEl.querySelectorAll('.unread').forEach(el => el.classList.remove('unread'));
              updateBadge(0);
            });
          }

          // Poll unread count
          async function pollUnread() {
            try {
              const res = await fetch(APP_URL + '/api/notifications/unread');
              const data = await res.json();
              const count = data.count ?? data.data ?? 0;
              updateBadge(count);
            } catch (e) {}
          }

          function updateBadge(count) {
            if (badge) {
              badge.textContent = count;
              badge.style.display = count > 0 ? '' : 'none';
            }
          }

          function escHtml(s) {
            const d = document.createElement('div');
            d.textContent = s || '';
            return d.innerHTML;
          }

          function timeAgo(dateStr) {
            if (!dateStr) return '';
            const diff = Math.floor((Date.now() - new Date(dateStr).getTime()) / 1000);
            if (diff < 60) return 'à l\'instant';
            if (diff < 3600) return Math.floor(diff / 60) + ' min';
            if (diff < 86400) return Math.floor(diff / 3600) + ' h';
            return Math.floor(diff / 86400) + ' j';
          }

          // Poll every 30 seconds
          pollUnread();
          setInterval(pollUnread, 30000);
        })();
      </script>