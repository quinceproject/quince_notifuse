<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\Notifuse\Source;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Configuration;
use Customer;
use Db;
use Module;
use Quince\Notifuse\Api\NotifuseClient;
use Quince\Notifuse\Api\NotifuseException;
use Quince\Notifuse\Queue\Sender;
use Quince\Notifuse\Settings\NotifuseSettings;

/**
 * Zapis na newsletter ważny dopiero po kliknięciu w link z maila Notifuse.
 *
 * Działa razem z Quince CMP: CMP pyta, czy zapis w danym języku wymaga
 * potwierdzenia (wymaga, gdy dla języka jest wybrana lista), wstrzymuje
 * zaznaczenie i oddaje nam prośbę. My zapisujemy adres przez publiczne
 * `/subscribe` (Notifuse wysyła mail z linkiem) i sprawdzamy w cronie, czy
 * klient kliknął. Wynik oddajemy do CMP: zgoda z chwilą kliknięcia albo
 * wygaśnięcie prośby. Bez Quince CMP ta klasa nic nie robi, a zapis idzie
 * jak dawniej, prosto ze zmiany flagi na koncie.
 *
 * Link potwierdzający w Notifuse nie wygasa, a prośba w Notifuse nie znika
 * sama, więc o tym, jak długo czekamy, decyduje ustawienie modułu. Spóźnione
 * kliknięcie łapie nocne uzgodnienie list.
 */
final class Confirmation
{
    public const TABLE = 'quince_notifuse_pending';

    /** Kod zgody na newsletter w Quince CMP. */
    public const CODE = 'newsletter';

    /** Ile próśb sprawdzamy w jednym przebiegu crona. */
    private const NA_PRZEBIEG = 40;

    /** Ile stron po 100 kontaktów czyta jedno uzgodnienie list. */
    private const STRON_UZGODNIENIA = 50;

    /** Kiedy ostatnio uzgodniono listy sklepu (znacznik czasu, per sklep). */
    private const OSTATNIE_UZGODNIENIE = 'QUINCE_NOTIFUSE_LAST_RECONCILE';

    public function __construct(
        private readonly NotifuseSettings $ustawienia = new NotifuseSettings(),
        private readonly Sender $wysylka = new Sender()
    ) {
    }

    /** Czy zapis w tym sklepie i języku czeka na kliknięcie w link. */
    public function wymaga(string $code, int $idShop, int $idLang): bool
    {
        return $code === self::CODE
            && self::cmp() !== null
            && $this->ustawienia->polaczenieUstawione($idShop)
            && ($this->ustawienia->listy($idShop)[$idLang] ?? '') !== '';
    }

    /**
     * Prośba o zapis z Quince CMP: zapis w Notifuse (mail z linkiem) i wpis
     * do sprawdzania w cronie.
     */
    public function prosba(string $email, int $idCustomer, int $idShop, int $idLang, string $source): void
    {
        $idListy = $this->ustawienia->listy($idShop)[$idLang] ?? '';

        if ($idListy === '' || !\Validate::isEmail($email)) {
            return;
        }

        $klient = $idCustomer > 0 ? new Customer($idCustomer) : null;
        $kontakt = $klient instanceof Customer && $klient->id
            ? Account::kontakt($klient, $idShop)
            : ['email' => $email, 'language' => (string) \Language::getIsoById($idLang), Account::POLE_SKLEP => Account::sklep($idShop)];

        $this->wysylka->dodajIWyslij($idShop, 'subscribe', $idListy, $email, [
            'contact' => $kontakt,
            'list_ids' => [$idListy],
        ]);

        $teraz = time();
        $dni = max(1, (int) $this->ustawienia->get('CONFIRM_DAYS', $idShop));
        $db = Db::getInstance();

        // Jedna prośba na adres i sklep: ponowny zapis odnawia termin.
        $db->delete(self::TABLE, '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop);
        $db->insert(self::TABLE, [
            'id_shop' => $idShop,
            'email' => pSQL($email),
            'id_lang' => $idLang,
            'list_id' => pSQL($idListy),
            'date_add' => date('Y-m-d H:i:s', $teraz),
            'next_check' => date('Y-m-d H:i:s', $teraz + 300),
            'expires_at' => date('Y-m-d H:i:s', $teraz + $dni * 86400),
        ]);

        if ($source !== 'newsletter') {
            self::komunikat($idLang);
        }
    }

    /**
     * Przebieg crona: prośby, których czas sprawdzenia minął.
     *
     * @return array{confirmed:int,expired:int,waiting:int}
     */
    public function sprawdz(): array
    {
        $wynik = ['confirmed' => 0, 'expired' => 0, 'waiting' => 0];
        $cmp = self::cmp();

        if ($cmp === null) {
            return $wynik;
        }

        $wiersze = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '`
             WHERE `next_check` <= "' . pSQL(date('Y-m-d H:i:s')) . '"
             ORDER BY `next_check` ASC
             LIMIT ' . self::NA_PRZEBIEG
        ) ?: [];

        foreach ($wiersze as $wiersz) {
            $wynik[$this->sprawdzJedna($cmp, $wiersz)]++;
        }

        return $wynik;
    }

    /**
     * Raz na dobę: listy w Notifuse a stan w sklepie. Łapie kliknięcie po
     * wygaśnięciu prośby i wypis, który nie wrócił przez system zewnętrzny.
     *
     * @return array{confirmed:int,withdrawn:int}|null null, gdy jeszcze nie pora
     */
    public function uzgodnij(int $idShop): ?array
    {
        $cmp = self::cmp();
        $klucz = self::OSTATNIE_UZGODNIENIE . '_' . $idShop;

        if ($cmp === null || !$this->ustawienia->polaczenieUstawione($idShop)
            || time() - (int) Configuration::getGlobalValue($klucz) < 86400) {
            return null;
        }

        Configuration::updateGlobalValue($klucz, (string) time());

        $u = $this->ustawienia->all($idShop);
        $klient = new NotifuseClient($u['URL'], $u['WORKSPACE'], $u['API_KEY']);
        $wynik = ['confirmed' => 0, 'withdrawn' => 0];

        foreach (array_unique($this->ustawienia->listy($idShop)) as $idListy) {
            // Potwierdzenie zapisuje się tylko tam, gdzie w sklepie była prośba
            // tej osoby (pilnuje tego CMP), więc kontakty spoza sklepu nie wejdą.
            foreach ($this->kontakty($klient, $idListy, 'active') as [$email, $kiedy]) {
                if ($cmp->consentOf(self::CODE, $email, $idShop) !== true
                    && $cmp->confirmConsent(self::CODE, $email, $idShop, $kiedy)) {
                    $wynik['confirmed']++;
                    $this->usun($email, $idShop);
                }
            }

            foreach ($this->kontakty($klient, $idListy, 'unsubscribed') as [$email]) {
                if ($cmp->consentOf(self::CODE, $email, $idShop) === true
                    && $cmp->withdrawConsent(self::CODE, $email, $idShop, 'notifuse')) {
                    $wynik['withdrawn']++;
                }
            }
        }

        return $wynik;
    }

    public static function installTable(): bool
    {
        return (bool) Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
                `id_quince_notifuse_pending` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_shop` INT(11) UNSIGNED NOT NULL,
                `email` VARCHAR(255) NOT NULL,
                `id_lang` INT(11) UNSIGNED NOT NULL DEFAULT 0,
                `list_id` VARCHAR(64) NOT NULL DEFAULT "",
                `date_add` DATETIME NOT NULL,
                `next_check` DATETIME NOT NULL,
                `expires_at` DATETIME NOT NULL,
                PRIMARY KEY (`id_quince_notifuse_pending`),
                UNIQUE KEY `email_shop` (`email`, `id_shop`),
                KEY `next_check` (`next_check`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    public static function dropTable(): bool
    {
        return (bool) Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE . '`');
    }

    /**
     * @param array<string,mixed> $wiersz
     *
     * @return 'confirmed'|'expired'|'waiting'
     */
    private function sprawdzJedna(Module $cmp, array $wiersz): string
    {
        $email = (string) $wiersz['email'];
        $idShop = (int) $wiersz['id_shop'];
        $idListy = (string) $wiersz['list_id'];

        try {
            [$status, $kiedy] = $this->zapisNaLiscie($idShop, $email, $idListy);
        } catch (NotifuseException $e) {
            // Notifuse nie odpowiada: spróbujemy przy następnym przebiegu.
            $this->odloz($wiersz, 300);

            return 'waiting';
        }

        if ($status === 'active') {
            $cmp->confirmConsent(self::CODE, $email, $idShop, $kiedy);
            $this->usun($email, $idShop);

            return 'confirmed';
        }

        // Adres odbija albo zgłosił spam: kliknięcia nie będzie.
        if (in_array($status, ['bounced', 'complained'], true) || strtotime((string) $wiersz['expires_at']) <= time()) {
            $cmp->expireConsent(self::CODE, $email, $idShop);
            $this->usun($email, $idShop);

            return 'expired';
        }

        $wiek = time() - (int) strtotime((string) $wiersz['date_add']);

        // Większość klika od razu: pierwsza godzina co 5 minut, do końca doby
        // co godzinę, potem raz dziennie.
        $this->odloz($wiersz, $wiek < 3600 ? 300 : ($wiek < 86400 ? 3600 : 86400));

        return 'waiting';
    }

    /**
     * Status zapisu adresu na liście i chwila jego ostatniej zmiany.
     *
     * @return array{0:string,1:string}
     */
    private function zapisNaLiscie(int $idShop, string $email, string $idListy): array
    {
        $u = $this->ustawienia->all($idShop);
        $kontakt = (new NotifuseClient($u['URL'], $u['WORKSPACE'], $u['API_KEY']))->kontakt($email) ?? [];

        foreach ((array) ($kontakt['contact_lists'] ?? []) as $zapis) {
            if (is_array($zapis) && (string) ($zapis['list_id'] ?? '') === $idListy && empty($zapis['deleted_at'])) {
                return [(string) ($zapis['status'] ?? ''), (string) ($zapis['updated_at'] ?? '')];
            }
        }

        return ['', ''];
    }

    /**
     * Adresy z danym statusem na liście i chwila zmiany statusu.
     *
     * @return \Generator<int,array{0:string,1:string}>
     */
    private function kontakty(NotifuseClient $klient, string $idListy, string $status): \Generator
    {
        $kursor = '';

        for ($strona = 0; $strona < self::STRON_UZGODNIENIA; ++$strona) {
            $odpowiedz = $klient->kontaktyNaLiscie($idListy, $status, $kursor);

            foreach ($odpowiedz['contacts'] as $kontakt) {
                $kiedy = '';

                foreach ((array) ($kontakt['contact_lists'] ?? []) as $zapis) {
                    if (is_array($zapis) && (string) ($zapis['list_id'] ?? '') === $idListy) {
                        $kiedy = (string) ($zapis['updated_at'] ?? '');
                    }
                }

                if (\Validate::isEmail((string) ($kontakt['email'] ?? ''))) {
                    yield [(string) $kontakt['email'], $kiedy];
                }
            }

            $kursor = $odpowiedz['next_cursor'];

            if ($kursor === '') {
                return;
            }
        }
    }

    /** @param array<string,mixed> $wiersz */
    private function odloz(array $wiersz, int $sekund): void
    {
        Db::getInstance()->update(
            self::TABLE,
            ['next_check' => date('Y-m-d H:i:s', time() + $sekund)],
            '`id_quince_notifuse_pending` = ' . (int) $wiersz['id_quince_notifuse_pending']
        );
    }

    private function usun(string $email, int $idShop): void
    {
        Db::getInstance()->delete(self::TABLE, '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop);
    }

    /**
     * Informacja dla klienta po rejestracji albo zmianie konta: zapis czeka
     * na kliknięcie w link. Przy zapisie w bloku newslettera komunikat
     * pokazuje sam blok, więc tu go nie dokładamy.
     */
    private static function komunikat(int $idLang): void
    {
        $kontroler = \Context::getContext()->controller;

        if (!$kontroler instanceof \FrontController) {
            return;
        }

        $kontroler->info[] = \Context::getContext()->getTranslator()->trans(
            'Check your inbox: we have sent you a link to confirm your newsletter subscription.',
            [],
            'Modules.Quincenotifuse.Shop',
            (string) (new \Language($idLang))->locale ?: null
        );
    }

    /** Quince CMP z obsługą potwierdzeń (od 0.6.0), albo null. */
    private static function cmp(): ?Module
    {
        $cmp = Module::getInstanceByName('quince_cmp');

        return $cmp instanceof Module && Module::isEnabled('quince_cmp') && method_exists($cmp, 'confirmConsent') ? $cmp : null;
    }
}
