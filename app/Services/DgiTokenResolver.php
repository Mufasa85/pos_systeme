<?php

namespace App\Services;

use App\Models\CompanyInfo;
use App\Models\Shop;

/**
 * DgiTokenResolver — point UNIQUE de résolution de l'émetteur DGI et de son
 * token.
 *
 * Ce service remplace les CINQ cascades de résolution qui vivaient dans
 * `routes/api.php` (POST /api/dgi, /api/dgi/sms, /api/service-bill),
 * `DgiSyncService::resolveToken()` et `DgiReportService::resolveToken()`.
 * La duplication était la cause du bug : un `super_admin` sans boutique en
 * session obtenait un token vide → « Token DGI non configuré pour cette
 * boutique » (HTTP 500), alors qu'un token de société existe.
 *
 * TROIS RÈGLES DISTINCTES
 * -----------------------
 * 1. ÉMISSION   → `resolveEmitter()`      : qui parle à la DGI au moment
 *    d'émettre une facture.
 * 2. RELECTURE  → `resolveEmitterByIsf()` : qui parle quand on relit une
 *    facture DÉJÀ émise (l'ISF de la vente désigne son émetteur).
 * 3. AFFICHAGE  → `resolveIdentityEmitter()` : quelles informations
 *    légales sont imprimées en tête de la facture.
 *
 * RÈGLES MÉTIER (cf. docs/PLAN_RESOLUTION_EMETTEUR_DGI.md)
 * ------------------------------------------------------
 * R1 — un `super_admin` s'identifie auprès de la DGI avec `company_info` :
 *       `company_info.token` (secret), `company_info.isf` (ISF) et
 *       `company_info.*` (en-tête de facture).
 * R2 — sinon (société sans token exploitable), l'émetteur retombe sur le
 *       PREMIER shop utilisable (le plus petit `shops.id`).
 * R3 — un utilisateur non `super_admin` utilise SA boutique
 *       (`$_SESSION['shop_id']`) : si sa boutique n'a pas de token, le token
 *       reste VIDE et l'appelant conserve son message d'erreur
 *       (« Token DGI non configuré pour cette boutique »). On ne substitue
 *       jamais le token d'une autre boutique au sien.
 * R4 — la boutique émettrice d'une FACTURE reste celle de la vente
 *       (`ventes.shop_id`) : R1/R2 ne concernent que le cas où aucune
 *       boutique n'est déterminée.
 *
 * ⚠️ COLLISION `company_info.isf` == `shops.isf` (boutique 1) : c'est le cas
 * réel en base. La règle qui donne la priorité à la société est donc
 * neutralisée quand la boutique de la session porte EXACTEMENT l'ISF demandé
 * ET que l'utilisateur n'est pas super_admin : sans cette garde, le caissier
 * de la boutique 1 verrait son token remplacé par celui de la société
 * (régression d'émission). Le super_admin, lui, émet au nom de la société.
 */
class DgiTokenResolver
{
    public const SOURCE_SHOP = 'shop';
    public const SOURCE_COMPANY = 'company';

    // ─────────────────────────────────────────────────────────────────
    // 1. ÉMISSION
    // ─────────────────────────────────────────────────────────────────

    /**
     * Résout l'émetteur DGI d'une ÉMISSION de facture.
     *
     * Cascade :
     *   0. ISF demandé par le client :
     *      - super_admin  → la boutique portant cet ISF si elle existe et a
     *        un token, sinon la société ;
     *      - utilisateur   → SA boutique, toujours (une demande ne peut
     *        pas faire émettre au nom d'une autre boutique).
     *   1. la boutique de la session (R3) ;
     *   2. la société (R1) ;
     *   3. le premier shop utilisable (R2) ;
     *   4. échec : token vide → l'appelant garde son message d'erreur.
     *
     * @param int|null    $sessionShopId boutique de la session (null pour un
     *                                 super_admin sans boutique)
     * @param string|null $requestedIsf  ISF envoyé par le client
     * @param bool        $isSuperAdmin  le rôle décide de l'identité
     *
     * @return array{source:string|null, shop:array|null, company:array|null,
     *               isf:string, token:string, homologation:bool}
     */
    public function resolveEmitter(
        ?int $sessionShopId = null,
        ?string $requestedIsf = null,
        bool $isSuperAdmin = false
    ): array {
        $company      = $this->readCompany();
        $sessionShop  = $this->readShop($sessionShopId);
        $requestedIsf = trim((string)$requestedIsf);

        // ── Étape 0 : un émetteur est demandé explicitement ──────────
        if ($requestedIsf !== '') {
            $emitter = $this->resolveRequestedIsf($requestedIsf, $company, $sessionShop, $isSuperAdmin);
            if ($emitter !== null) {
                return $emitter;
            }
        }

        // ── Étape 1 : R3 — la boutique de la session ─────────────────
        // Le token peut être vide : c'est le garde « Token DGI non
        // configuré » qui joue son rôle (le caissier doit configurer SA
        // boutique, il n'hérite pas du token d'une autre).
        if (!$isSuperAdmin && $sessionShopId !== null) {
            if ($sessionShop === null) {
                // Boutique de session introuvable (supprimée) : aucun
                // émetteur, aucun token. On n'emprunte pas celui de la
                // société.
                return $this->emptyEmitter($company);
            }

            return $this->shopEmitter($sessionShop, $company);
        }

        // ── Étape 2 : R1 — la société ─────────────────────────────────
        if ($this->hasCompanyToken($company)) {
            return $this->companyEmitter($company, $sessionShop);
        }

        // ── Étape 3 : R2 — le premier shop utilisable ────────────────
        $firstShop = $this->readFirstUsableShop();
        if ($firstShop !== null) {
            return $this->shopEmitter($firstShop, $company);
        }

        // ── Étape 4 : échec ───────────────────────────────────────────
        return $this->emptyEmitter($company);
    }

    /**
     * Le token seul (raccourci).
     */
    public function resolveToken(
        ?int $sessionShopId = null,
        ?string $requestedIsf = null,
        bool $isSuperAdmin = false
    ): string {
        $emitter = $this->resolveEmitter($sessionShopId, $requestedIsf, $isSuperAdmin);

        return (string)($emitter['token'] ?? '');
    }

    /**
     * Résout l'émetteur d'un ISF demandé (étape 0 de l'émission).
     *
     * @return array|null l'émetteur, ou null pour continuer la cascade
     */
    private function resolveRequestedIsf(
        string $requestedIsf,
        ?array $company,
        ?array $sessionShop,
        bool $isSuperAdmin
    ): ?array {
        // La société porte cet ISF et dispose d'un token.
        if ($this->hasCompanyToken($company) && trim((string)($company['isf'] ?? '')) === $requestedIsf) {
            // La boutique de la session prime quand elle porte le MÊME ISF et
            // que l'utilisateur n'est pas super_admin : sinon le caissier de
            // la boutique 1 (ISF identique à celui de la société en base)
            // verrait son token remplacé par celui de la société.
            $sessionWins = $sessionShop !== null
                && !$isSuperAdmin
                && trim((string)($sessionShop['isf'] ?? '')) === $requestedIsf;

            if (!$sessionWins) {
                return $this->companyEmitter($company, $sessionShop);
            }
        }

        // Une boutique active porte cet ISF et a un token.
        $shop = $this->readShopByIsf($requestedIsf);
        if ($shop !== null && $this->isShopUsable($shop)) {
            // ⚠️ Un utilisateur NON super_admin ne peut pas faire émettre au
            // nom d'une autre boutique : c'est sa boutique qui parle.
            if ($isSuperAdmin || $this->isSameShop($sessionShop, $shop)) {
                return $this->shopEmitter($shop, $company);
            }
        }

        // La boutique de la session porte cet ISF : elle reste l'émetteur
        // (token éventuellement vide → message d'erreur inchangé).
        if ($sessionShop !== null
            && !$isSuperAdmin
            && trim((string)($sessionShop['isf'] ?? '')) === $requestedIsf
        ) {
            return $this->shopEmitter($sessionShop, $company);
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────────
    // 2. RELECTURE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Résout l'émetteur d'une facture DÉJÀ émise.
     *
     * L'ISF de la vente désigne l'émetteur : on relit donc la facture de B
     * avec le token de B, même si c'est un super_admin qui la consulte
     * (cf. R4).
     *
     * Cascade (identique à l'ancienne) :
     *   1. la société, si elle porte cet ISF et a un token ;
     *   2. la boutique portant cet ISF (active, avec token) ;
     *   3. la boutique émettrice de la vente (`fallbackShopId`), avec token ;
     *   4. le token de la société (dernier recours).
     *
     * @param string      $isf           ISF de la facture relue
     * @param int|null    $fallbackShopId boutique émettrice de la vente
     */
    public function resolveEmitterByIsf(string $isf, ?int $fallbackShopId = null): array
    {
        $isf = trim($isf);
        $company = $this->readCompany();

        if ($isf === '') {
            return $this->emptyEmitter($company);
        }

        // 1. La société porte cet ISF.
        if ($this->hasCompanyToken($company) && trim((string)($company['isf'] ?? '')) === $isf) {
            return $this->companyEmitter($company, null);
        }

        // 2. La boutique portant cet ISF.
        $shop = $this->readShopByIsf($isf);
        if ($shop !== null && $this->isShopUsable($shop)) {
            return $this->shopEmitter($shop, $company);
        }

        // 3. La boutique émettrice de la vente.
        if ($fallbackShopId) {
            $fallback = $this->readShop($fallbackShopId);
            if ($fallback !== null && $this->isShopUsable($fallback)) {
                return $this->shopEmitter($fallback, $company);
            }
        }

        // 4. Dernier recours : le token de la société.
        if ($this->hasCompanyToken($company)) {
            return $this->companyEmitter($company, null);
        }

        return $this->emptyEmitter($company);
    }

    /**
     * Token de la société (`company_info.token`), ou '' si absent.
     */
    public function companyToken(): string
    {
        return trim((string)($this->readCompany()['token'] ?? ''));
    }

    // ─────────────────────────────────────────────────────────────────
    // 3. AFFICHAGE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Émetteur d'AFFICHAGE (en-tête de facture, ticket, aperçu mobile).
     *
     *   - un `super_admin` affiche la SOCIÉTÉ (company_info) — il n'a pas
     *     de boutique « à lui » ;
     *   - un utilisateur de boutique affiche SA boutique.
     *
     * Elle est volontairement plus tolérante que l'émission : une société
     * sans token DGI reste affichable (les identifiants légaux ne dépendent
     * pas du secret d'accès). Le token n'est de toute façon pas transmis ici.
     *
     * @return array{source:string|null, shop:array|null, company:array|null,
     *               isf:string, token:string, homologation:bool}
     */
    public function resolveIdentityEmitter(?int $sessionShopId = null, bool $isSuperAdmin = false): array
    {
        $company     = $this->readCompany();
        $sessionShop = $this->readShop($sessionShopId);

        // Le super_admin affiche la société, si elle est exploitable.
        if ($isSuperAdmin && $this->hasCompanyIdentity($company)) {
            return $this->companyEmitter($company, $sessionShop);
        }

        if ($sessionShop !== null) {
            return $this->shopEmitter($sessionShop, $company);
        }

        // Aucun boutique en session : on retombe sur le premier shop
        // utilisable. ⚠️ Pour un utilisateur NON super_admin, on ne renvoie
        // JAMAIS la société : son identité (et son token DGI) reste celle
        // d'une boutique.
        $firstShop = $this->readFirstUsableShop();
        if ($firstShop !== null) {
            return $this->shopEmitter($firstShop, $company);
        }

        // Super_admin sans société exploitable : la société reste l'identité
        // affichée (les identifiants légaux ne dépendent pas du token).
        if ($isSuperAdmin && $this->hasCompanyIdentity($company)) {
            return $this->companyEmitter($company, null);
        }

        return $this->emptyEmitter($company);
    }

    /**
     * Payload « émetteur » destiné au client (POS web + app mobile).
     *
     * ⚠️ Le token DGI n'y figure JAMAIS : c'est un secret API.
     *
     * @return array{source:string, name:string|null, address:string|null,
     *               phone:string|null, email:string|null, ice:string|null,
     *               rccm:string|null, isf:string|null, nid:string|null,
     *               pdv:string|null, homologated:bool}|null
     */
    public function buildEmitterPayload(?array $emitter): ?array
    {
        if (!$emitter || empty($emitter['source'])) {
            return null;
        }

        $source  = (string)$emitter['source'];
        $shop    = $emitter['shop'] ?? null;
        $company = $emitter['company'] ?? null;

        if ($source === self::SOURCE_SHOP && is_array($shop)) {
            return [
                'source'      => $source,
                'name'        => $shop['nom'] ?? null,
                'address'     => $shop['adresse'] ?? null,
                'phone'       => $shop['telephone'] ?? null,
                'email'       => $shop['email'] ?? null,
                'ice'         => $shop['ice'] ?? null,
                'rccm'        => $shop['rccm'] ?? null,
                'isf'         => $shop['isf'] ?? null,
                'nid'         => $shop['nid'] ?? null,
                'pdv'         => $shop['pdv'] ?? null,
                'homologated' => (bool)($emitter['homologation'] ?? false),
            ];
        }

        // Source = société : les identifiants légaux viennent de `company_info`.
        return [
            'source'      => $source,
            'name'        => $company['name'] ?? null,
            'address'     => $company['address'] ?? null,
            'phone'       => $company['phone'] ?? null,
            'email'       => $company['email'] ?? null,
            'ice'         => $company['ice'] ?? null,
            'rccm'        => $company['rccm'] ?? null,
            'isf'         => $company['isf'] ?? null,
            'nid'         => $company['nid'] ?? null,
            'pdv'         => $company['pdv'] ?? null,
            'homologated' => (bool)($emitter['homologation'] ?? false),
        ];
    }

    // ── Construction des émetteurs ────────────────────────────────────

    /**
     * Émetteur = une boutique.
     *
     * Le token d'une boutique INACTIVE n'est jamais transmis : une boutique
     * désactivée ne doit pas pouvoir émettre.
     */
    private function shopEmitter(array $shop, ?array $company): array
    {
        $active = (int)($shop['actif'] ?? 1) === 1;

        return [
            'source'       => self::SOURCE_SHOP,
            'shop'         => $shop,
            'company'      => $company,
            'isf'          => trim((string)($shop['isf'] ?? '')),
            'token'        => $active ? trim((string)($shop['token'] ?? '')) : '',
            'homologation' => (int)($shop['homologation'] ?? 0) === 1,
        ];
    }

    /**
     * Émetteur = la société.
     *
     * `company_info` n'a pas de colonne `homologation` : on prend celle de la
     * boutique de session (c'est le RCCM/licence de la boutique qui porte la
     * vente qui reste opposable), sinon celle du premier shop utilisable,
     * sinon false.
     */
    private function companyEmitter(array $company, ?array $sessionShop): array
    {
        $homologation = (int)($sessionShop['homologation'] ?? 0) === 1;

        if (!$homologation) {
            $firstShop = $this->readFirstUsableShop();
            $homologation = (int)($firstShop['homologation'] ?? 0) === 1;
        }

        return [
            'source'       => self::SOURCE_COMPANY,
            'shop'         => null,
            'company'      => $company,
            'isf'          => trim((string)($company['isf'] ?? '')),
            'token'        => trim((string)($company['token'] ?? '')),
            'homologation' => $homologation,
        ];
    }

    /**
     * Échec : aucun émetteur, aucun token.
     */
    private function emptyEmitter(?array $company): array
    {
        return [
            'source'       => null,
            'shop'         => null,
            'company'      => $company,
            'isf'          => '',
            'token'        => '',
            'homologation' => false,
        ];
    }

    // ── Lectures BDD ───────────────────────────────────────────────────

    private function readCompany(): ?array
    {
        try {
            $company = (new CompanyInfo())->get();

            return is_array($company) ? $company : null;
        } catch (\Throwable $e) {
            error_log('[DgiTokenResolver] Lecture company_info impossible: ' . $e->getMessage());

            return null;
        }
    }

    private function readShop(?int $shopId): ?array
    {
        if (!$shopId) {
            return null;
        }

        try {
            $shop = (new Shop())->findById($shopId);

            return is_array($shop) ? $shop : null;
        } catch (\Throwable $e) {
            error_log('[DgiTokenResolver] Lecture boutique impossible: ' . $e->getMessage());

            return null;
        }
    }

    private function readShopByIsf(string $isf): ?array
    {
        try {
            $shop = (new Shop())->findByIsf($isf);

            return is_array($shop) ? $shop : null;
        } catch (\Throwable $e) {
            error_log('[DgiTokenResolver] Lecture boutique par ISF impossible: ' . $e->getMessage());

            return null;
        }
    }

    private function readFirstUsableShop(): ?array
    {
        try {
            $shop = (new Shop())->findFirstUsable();

            return is_array($shop) ? $shop : null;
        } catch (\Throwable $e) {
            error_log('[DgiTokenResolver] Lecture premier shop impossible: ' . $e->getMessage());

            return null;
        }
    }

    // ── Aides ──────────────────────────────────────────────────────────

    private function hasCompanyToken(?array $company): bool
    {
        return is_array($company) && trim((string)($company['token'] ?? '')) !== '';
    }

    /**
     * La société a-t-elle des identifiants suffisants pour être affichée ?
     *
     * Un simple ISF suffit : les identifiants légaux affichés sur la facture
     * ne dépendent pas du secret d'accès DGI.
     */
    private function hasCompanyIdentity(?array $company): bool
    {
        return is_array($company) && trim((string)($company['isf'] ?? '')) !== '';
    }

    private function isShopUsable(array $shop): bool
    {
        return (int)($shop['actif'] ?? 1) === 1
            && trim((string)($shop['token'] ?? '')) !== '';
    }

    /**
     * La boutique cherchée est-elle celle de la session ?
     */
    private function isSameShop(?array $sessionShop, array $shop): bool
    {
        if ($sessionShop === null) {
            return false;
        }

        return (int)($sessionShop['id'] ?? 0) === (int)($shop['id'] ?? 0);
    }
}
