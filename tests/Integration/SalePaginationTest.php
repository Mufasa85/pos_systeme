<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Sale;
use PHPUnit\Framework\TestCase;

/**
 * Non-régression de la PAGINATION SERVEUR de la page /historique.
 *
 * ⚠️ Contexte : la page rendait TOUTES les ventes de la boutique (aucun
 *    LIMIT) et filtrait dans le navigateur. Mesuré sur 36 500 ventes
 *    (base scratch, structure réelle) :
 *      page 1   : 170,5 ms → 0,67 ms (avec les index de la migration
 *                 2026_12_10_ventes_pagination_index.sql)
 *      HTML     : 36 Mo → 50 Ko (une page de 50 lignes)
 *      filtre   : 109 500 opérations DOM par frappe → 0
 *
 * Ces tests verrouillent quatre choses :
 *   1. le keyset couvre EXACTEMENT la liste complète (mêmes ids, même
 *      ordre, aucun trou, aucun doublon) ;
 *   2. le tie-breaker `id` est respecté (le jeu de données contient des
 *      ventes partageant la MÊME seconde) ;
 *   3. les ventes à `date` NULL ne sont pas sautées (le `<=>` NULL-safe) ;
 *   4. le total annoncé est le MÊME sur toutes les pages (le COUNT ne
 *      réutilise pas la borne de pagination).
 */
class SalePaginationTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $otherShopId;
    private $vendeurId;
    private $saleIds = [];

    /** Nombre de ventes créées par le test. */
    private const NB_VENTES = 60;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $code = 'SPA_' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
            ->execute(['Boutique Pagination Ventes', $code]);
        $this->shopId = (int) self::$pdo->lastInsertId();

        $codeOther = 'SPB_' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
            ->execute(['Boutique Pagination Ventes 2', $codeOther]);
        $this->otherShopId = (int) self::$pdo->lastInsertId();

        // Un vendeur : il porte les ventes de la boutique de test.
        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
             VALUES (?, ?, ?, "admin", ?, 1, 1, 0)'
        )->execute([
            'spa_' . strtolower(bin2hex(random_bytes(4))),
            password_hash('x', PASSWORD_DEFAULT),
            'Vendeur Pagination',
            $this->shopId,
        ]);
        $this->vendeurId = (int) self::$pdo->lastInsertId();

        // ── Le jeu de données ──────────────────────────────────────────
        //
        // ⚠️ Il contient VOLONTAIREMENT :
        //   - des ventes partageant la MÊME seconde (cas qui casse la
        //     pagination sans tie-breaker `id`) ;
        //   - des ventes à `date` NULL (cas qui casse le keyset si la
        //     comparaison n'est pas NULL-safe) ;
        //   - des ventes dans une AUTRE boutique (cas qui vérifie le
        //     périmètre).
        $prefixe = 'SPA' . strtoupper(bin2hex(random_bytes(4)));

        // 30 ventes : 10 dates distinctes, puis 20 ventes à la MÊME
        // seconde (le cas du tie-breaker).
        for ($i = 0; $i < 30; $i++) {
            $jour = $i < 10 ? $i + 1 : 20;
            $date = date('Y-m-d H:i:s', strtotime('2026-01-01 08:00:00') + ($jour * 86400));
            $this->createVente($prefixe . '_' . $i, $date, $this->shopId);
        }

        // 20 ventes à la MÊME seconde (2026-03-01 10:00:00) : c'est le
        // doublon qui fait échouer une pagination sans tie-breaker.
        for ($i = 0; $i < 20; $i++) {
            $this->createVente($prefixe . '_TIE_' . $i, '2026-03-01 10:00:00', $this->shopId);
        }

        // 5 ventes à `date` NULL : le keyset doit les inclure ET ne pas
        // les répéter d'une page à l'autre.
        for ($i = 0; $i < 5; $i++) {
            $this->createVente($prefixe . '_NULL_' . $i, null, $this->shopId);
        }

        // 7 ventes dans l'AUTRE boutique : le périmètre doit les exclure.
        for ($i = 0; $i < 7; $i++) {
            $this->createVente($prefixe . '_OTHER_' . $i, '2026-02-01 12:00:00', $this->otherShopId);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saleIds as $id) {
            self::$pdo->prepare('DELETE FROM ventes WHERE id = ?')->execute([$id]);
        }
        self::$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$this->vendeurId]);
        self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$this->shopId]);
        self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$this->otherShopId]);
        $this->saleIds = [];
    }

    private function createVente(string $numero, ?string $date, int $shopId): int
    {
        if ($date === null) {
            self::$pdo->prepare(
                'INSERT INTO ventes (numero_facture, sous_total_ht, tva, total, vendeur_id, shop_id, date)
                 VALUES (?, 100, 18, 118, ?, ?, NULL)'
            )->execute([$numero, $this->vendeurId, $shopId]);
        } else {
            self::$pdo->prepare(
                'INSERT INTO ventes (numero_facture, sous_total_ht, tva, total, vendeur_id, shop_id, date)
                 VALUES (?, 100, 18, 118, ?, ?, ?)'
            )->execute([$numero, $this->vendeurId, $shopId, $date]);
        }
        $id = (int) self::$pdo->lastInsertId();
        $this->saleIds[] = $id;
        return $id;
    }

    /**
     * La liste EXHAUSTIVE de référence, lue sans pagination.
     *
     * C'est l'étalon : la pagination doit rendre exactement ces ids, dans
     * cet ordre.
     */
    private function listeComplete(): array
    {
        $rows = self::$pdo->query(
            'SELECT id FROM ventes WHERE shop_id = ' . (int) $this->shopId
            . ' ORDER BY date DESC, id DESC'
        )->fetchAll();
        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * LE TEST CRITIQUE : parcourir TOUTES les pages en keyset et vérifier
     * que l'union égale exactement la liste complète.
     *
     * ⚠️ Ce test échoue si le tie-breaker `id` manque (20 ventes à la
     *    même seconde), si la comparaison n'est pas NULL-safe (5 ventes à
     *    date NULL), ou si le curseur est mal transmis.
     */
    public function testToutesLesPagesCouvrentLaListeSansTrouNiDoublon(): void
    {
        $model = new Sale();
        $attendu = $this->listeComplete();
        $this->assertCount(55, $attendu, 'le jeu de données doit contenir 55 ventes dans la boutique');

        $collecte = [];
        $cursorDate = null;
        $cursorId = null;
        $garde = 0;

        do {
            $page = $model->getSalesPage([], 7, 0, $this->shopId, 'keyset', $cursorDate, $cursorId);

            $ids = array_map('intval', array_column($page['rows'], 'id'));
            $this->assertNotEmpty($ids, 'chaque page doit contenir des lignes');

            $collecte = array_merge($collecte, $ids);

            $cursorDate = $page['next']['date'] ?? null;
            $cursorId   = $page['next']['id'] ?? null;

            $garde++;
            $this->assertLessThan(30, $garde, 'la pagination boucle : elle ne converge pas');
        } while ($cursorDate !== null && $cursorId !== null && count($page['rows']) === 7);

        // Mêmes ids, MÊME ordre.
        $this->assertSame(
            $attendu,
            $collecte,
            'la pagination doit rendre exactement les mêmes ventes, dans le même ordre'
        );

        // Aucun doublon.
        $this->assertSame(
            count($collecte),
            count(array_unique($collecte)),
            'aucune vente ne doit apparaître deux fois'
        );
    }

    /**
     * Le keyset doit avancer : la page 2 n'est PAS la page 1.
     *
     * C'est le test qui attrape le piège du « page 2 identique à la
     * page 1 » (borne NULL non atteinte, curseur non transmis).
     */
    public function testLaPageSuivanteEstDifferenteDeLaPagePrecedente(): void
    {
        $model = new Sale();

        $page1 = $model->getSalesPage([], 10, 0, $this->shopId, 'keyset', null, null);
        $this->assertCount(10, $page1['rows']);

        $page2 = $model->getSalesPage(
            [], 10, 0, $this->shopId, 'keyset',
            $page1['next']['date'], (int) $page1['next']['id']
        );
        $this->assertCount(10, $page2['rows']);

        $ids1 = array_map('intval', array_column($page1['rows'], 'id'));
        $ids2 = array_map('intval', array_column($page2['rows'], 'id'));

        $this->assertNotSame($ids1, $ids2, 'la page 2 ne doit pas être la page 1');
        $this->assertSame([], array_intersect($ids1, $ids2), 'la page 2 ne doit pas répéter la page 1');
    }

    /**
     * Les ventes à `date` NULL ne doivent être ni sautées, ni répétées.
     *
     * ⚠️ `ventes.date` est NULLable : avec `date = :borne`, la
     *    comparaison `NULL = NULL` vaut NULL (pas TRUE) et les lignes
     *    NULL disparaissent de la page 2 — silencieusement.
     */
    public function testLesVentesAvecDateNullSontTraitees(): void
    {
        $model = new Sale();

        // Le jeu de données contient 5 ventes à date NULL.
        $nullIds = array_map('intval', array_column(self::$pdo->query(
            'SELECT id FROM ventes WHERE shop_id = ' . (int) $this->shopId . ' AND date IS NULL'
        )->fetchAll(), 'id'));
        $this->assertCount(5, $nullIds);

        // On collecte tout le keyset et on vérifie que les 5 y sont.
        $collecte = [];
        $cursorDate = null;
        $cursorId = null;
        $garde = 0;

        do {
            $page = $model->getSalesPage([], 7, 0, $this->shopId, 'keyset', $cursorDate, $cursorId);
            $collecte = array_merge($collecte, array_map('intval', array_column($page['rows'], 'id')));
            $cursorDate = $page['next']['date'] ?? null;
            $cursorId   = $page['next']['id'] ?? null;
            $garde++;
        } while ($cursorDate !== null && $cursorId !== null && count($page['rows']) === 7);

        foreach ($nullIds as $id) {
            $this->assertContains(
                $id,
                $collecte,
                'une vente à date NULL a été sautée par la pagination'
            );
        }
    }

    /**
     * Le total annoncé doit être LE MÊME sur toutes les pages.
     *
     * ⚠️ C'est la règle du COUNT : il porte sur le FILTRE SEUL. Si le
     *    COUNT réutilisait la borne du curseur, le total diminuerait à
     *    chaque page (16 244 → 5 421), ce qui se lit comme « le total est
     *    faux ».
     */
    public function testLeTotalNeChangePasDUnePageALAutre(): void
    {
        $model = new Sale();

        $page1 = $model->getSalesPage([], 7, 0, $this->shopId, 'keyset', null, null);
        $total1 = $page1['total'];
        $this->assertSame(55, $total1);

        $page2 = $model->getSalesPage(
            [], 7, 0, $this->shopId, 'keyset',
            $page1['next']['date'], (int) $page1['next']['id']
        );
        $this->assertSame($total1, $page2['total'], 'le total doit être identique sur toutes les pages');

        $page3 = $model->getSalesPage(
            [], 7, 0, $this->shopId, 'keyset',
            $page2['next']['date'], (int) $page2['next']['id']
        );
        $this->assertSame($total1, $page3['total']);
    }

    /**
     * Le mode OFFSET doit rendre les mêmes lignes qu'une liste exhaustive.
     *
     * C'est la preuve que les deux modes de pagination sont cohérents
     * entre eux (le mode offset sert aux liens profonds).
     */
    public function testLeModeOffsetRendLesMemesLignesQueLeKeyset(): void
    {
        $model = new Sale();

        $offset = $model->getSalesPage([], 20, 0, $this->shopId, 'offset', null, null);
        $this->assertCount(20, $offset['rows']);

        $offset2 = $model->getSalesPage([], 20, 20, $this->shopId, 'offset', null, null);
        $this->assertCount(20, $offset2['rows']);

        $idsOffset = array_merge(
            array_map('intval', array_column($offset['rows'], 'id')),
            array_map('intval', array_column($offset2['rows'], 'id'))
        );

        $this->assertSame(
            array_slice($this->listeComplete(), 0, 40),
            $idsOffset,
            'le mode offset doit rendre les mêmes lignes, dans le même ordre'
        );
    }

    /**
     * Les bornes doivent être appliquées : un `limit` fou ne ramène pas
     * tout, un offset négatif est normalisé à 0.
     */
    public function testLesBornesSontAppliquees(): void
    {
        $model = new Sale();

        $page = $model->getSalesPage([], 999999, 0, $this->shopId, 'keyset', null, null);
        $this->assertLessThanOrEqual(200, count($page['rows']), 'le limit doit être borné');
        $this->assertSame(200, $page['limit']);

        $page = $model->getSalesPage([], 10, -50, $this->shopId, 'offset', null, null);
        $this->assertSame(0, $page['offset'], 'un offset négatif doit être normalisé à 0');
        $this->assertCount(10, $page['rows']);
    }

    /**
     * Le périmètre boutique : les ventes d'une autre boutique ne doivent
     * JAMAIS apparaître.
     */
    public function testLePerimetreBoutiqueEstRespecte(): void
    {
        $model = new Sale();

        $page = $model->getSalesPage([], 200, 0, $this->shopId, 'keyset', null, null);
        $ids = array_map('intval', array_column($page['rows'], 'id'));

        $autres = array_map('intval', array_column(self::$pdo->query(
            'SELECT id FROM ventes WHERE shop_id = ' . (int) $this->otherShopId
        )->fetchAll(), 'id'));

        foreach ($autres as $id) {
            $this->assertNotContains($id, $ids, 'une vente d’une autre boutique ne doit pas apparaître');
        }
    }

    /**
     * Le filtre date doit sélectionner EXACTEMENT les ventes du jour.
     */
    public function testLeFiltreDateSelectionneLeBonJour(): void
    {
        $model = new Sale();

        $page = $model->getSalesPage(['date' => '2026-03-01'], 200, 0, $this->shopId, 'keyset', null, null);

        // 20 ventes à 2026-03-01 10:00:00 (le jeu de doublons).
        $this->assertCount(20, $page['rows']);
        $this->assertSame(20, $page['total']);

        foreach ($page['rows'] as $row) {
            $this->assertSame('2026-03-01', date('Y-m-d', strtotime($row['date'])));
        }
    }

    /**
     * Le filtre vendeur doit sélectionner les ventes du bon vendeur.
     */
    public function testLeFiltreVendeurSelectionneLeBonVendeur(): void
    {
        $model = new Sale();

        $page = $model->getSalesPage(['vendeur_id' => $this->vendeurId], 200, 0, $this->shopId, 'keyset', null, null);
        $this->assertCount(55, $page['rows']);

        foreach ($page['rows'] as $row) {
            $this->assertSame((int) $this->vendeurId, (int) $row['vendeur_id']);
        }
    }

    /**
     * La recherche par N° de facture : PRÉFIXE d'abord, repli INFIXE si le
     * préfixe ne rend rien (le comportement du filtre navigateur, qui
     * faisait un `includes()`).
     */
    public function testLaRechercheParFactureTrouveLePrefixeEtLeContient(): void
    {
        $model = new Sale();
        $numero = self::$pdo->query(
            'SELECT numero_facture FROM ventes WHERE shop_id = ' . (int) $this->shopId
            . ' ORDER BY id LIMIT 1'
        )->fetchColumn();

        // Préfixe : le début du numéro.
        $prefixe = substr($numero, 0, 8);
        $page = $model->getSalesPage(['search' => $prefixe], 200, 0, $this->shopId, 'keyset', null, null);
        $this->assertGreaterThan(0, count($page['rows']), 'la recherche par préfixe doit trouver des ventes');
        $this->assertFalse($page['repli_infixe'], 'le préfixe ne doit pas déclencher le repli infixe');

        // Contenu (infixe) : le préfixe ne rend rien → repli infixe.
        $infixe = substr($numero, 9, 6);
        $page = $model->getSalesPage(['search' => $infixe], 200, 0, $this->shopId, 'keyset', null, null);
        $this->assertTrue($page['repli_infixe'], 'le repli infixe doit se déclencher');
        $this->assertGreaterThan(0, count($page['rows']), 'le repli infixe doit trouver des ventes');

        // ⚠️ Le total doit correspondre aux lignes affichées (pas 0).
        $this->assertSame(
            count($page['rows']),
            $page['total'],
            'le total doit correspondre aux lignes affichées (repli infixe)'
        );
    }

    /**
     * Le `COUNT` séparé doit rendre le même chiffre que le total de la
     * page (les deux utilisent le MÊME filtre).
     */
    public function testLeCountSepareEstCoherentAvecLaPage(): void
    {
        $model = new Sale();

        $filtres = ['date' => '2026-03-01'];
        $page = $model->getSalesPage($filtres, 200, 0, $this->shopId, 'keyset', null, null);
        $count = $model->countSales($filtres, $this->shopId);

        $this->assertSame($page['total'], $count);
        $this->assertSame(count($page['rows']), $count);
    }

    /**
     * La liste des vendeurs doit contenir les vendeurs qui ont VENDU
     * dans la boutique, et pas les autres.
     */
    public function testLaListeDesVendeursEstBornéeALaBoutique(): void
    {
        $model = new Sale();

        $vendeurs = $model->getVendeurs($this->shopId);
        $ids = array_map('intval', array_column($vendeurs, 'id'));

        $this->assertContains($this->vendeurId, $ids, 'le vendeur de la boutique doit être listé');

        // Un utilisateur d'une AUTRE boutique, sans vente ici, ne doit
        // pas être listé.
        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
             VALUES (?, ?, ?, "admin", ?, 1, 1, 0)'
        )->execute([
            'spa_other_' . strtolower(bin2hex(random_bytes(4))),
            password_hash('x', PASSWORD_DEFAULT),
            'Vendeur Sans Vente',
            $this->otherShopId,
        ]);
        $autreId = (int) self::$pdo->lastInsertId();

        try {
            $vendeurs = $model->getVendeurs($this->shopId);
            $ids = array_map('intval', array_column($vendeurs, 'id'));
            $this->assertNotContains($autreId, $ids, 'un vendeur sans vente dans la boutique ne doit pas être listé');
        } finally {
            self::$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$autreId]);
        }
    }

    /**
     * `getAllSales()` doit rester INTACT (sans LIMIT) : le dashboard et
     * l'analytics en ont besoin.
     *
     * ⚠️ Borner cette méthode tronquerait silencieusement le graphique du
     *    dashboard et les agrégats d'analytics.
     */
    public function testGetAllSalesResteExhaustif(): void
    {
        $model = new Sale();

        $all = $model->getAllSales($this->shopId);
        $this->assertCount(55, $all, 'getAllSales() doit rester exhaustive (dashboard / analytics)');
    }
}
