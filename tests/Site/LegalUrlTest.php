<?php

declare(strict_types=1);

namespace Edict\Tests\Site;

use Edict\Site\SiteSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegalUrlTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function values(): iterable
    {
        yield 'nothing' => ['', ''];
        yield 'a page here' => ['impressum', '/impressum'];
        yield 'an address elsewhere' => ['https://network.example/datenschutz/#dienst-edict', 'https://network.example/datenschutz/#dienst-edict'];
        yield 'plain http' => ['http://network.example/impressum/', ''];
        yield 'script' => ['javascript:alert(1)', ''];
        yield 'protocol-relative' => ['//network.example/impressum/', ''];
        yield 'a path' => ['../etc/passwd', ''];
    }

    #[DataProvider('values')]
    public function testOnlyAPageOrAnHttpsAddressBecomesALink(string $stored, string $link): void
    {
        self::assertSame($link, SiteSettings::legalUrl($stored));
    }

    public function testAnEnglishPageLinksTheEnglishVersionWhereThereIsOne(): void
    {
        $site = new SiteSettings('decree', 'Edict', '', [], [], 'impressum', 'https://network.example/datenschutz/', imprintEn: 'https://network.example/imprint/');

        self::assertSame([
            ['label' => 'Legal notice', 'url' => 'https://network.example/imprint/'],
            ['label' => 'Datenschutz', 'url' => 'https://network.example/datenschutz/'],
        ], $site->legalLinks('en'));
        foreach (['de', null] as $lang) {
            self::assertSame([
                ['label' => 'Impressum', 'url' => '/impressum'],
                ['label' => 'Datenschutz', 'url' => 'https://network.example/datenschutz/'],
            ], $site->legalLinks($lang));
        }
        self::assertSame([], (new SiteSettings('decree', 'Edict', '', [], [], '', '', imprintEn: 'javascript:alert(1)'))->legalLinks('en'));

        $terms = new SiteSettings('decree', 'Edict', '', [], [], '', '', terms: 'nutzungsbedingungen', termsEn: 'terms');
        self::assertSame([['label' => 'Nutzungsbedingungen', 'url' => '/nutzungsbedingungen']], $terms->legalLinks('de'));
        self::assertSame([], (new SiteSettings('decree', 'Edict', '', [], [], '', '', termsEn: 'https://network.example/terms/'))->legalLinks('de'), 'no German version, no link');
    }
}
