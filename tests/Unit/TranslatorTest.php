<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Support\Translator;
use PHPUnit\Framework\TestCase;

final class TranslatorTest extends TestCase
{
    private Translator $t;

    protected function setUp(): void
    {
        $this->t = Translator::fromFile(dirname(__DIR__, 2) . '/resources/lang/ca.php');
    }

    public function testPlaceholdersMatchWholeNames(): void
    {
        self::assertSame('Pàgina 1 de 12', $this->t->get('history.page_of', ['page' => 1, 'pages' => 12]));
    }

    public function testMissingKeyReturnsKey(): void
    {
        self::assertSame('no.such.key', $this->t->get('no.such.key'));
    }

    public function testCatalanStringsPresent(): void
    {
        self::assertSame('Dades històriques', $this->t->get('history.title'));
    }
}
