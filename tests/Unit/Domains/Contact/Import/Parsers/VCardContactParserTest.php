<?php

namespace Tests\Unit\Domains\Contact\Import\Parsers;

use App\Domains\Contact\Import\Parsers\VCardContactParser;
use PHPUnit\Framework\TestCase;

class VCardContactParserTest extends TestCase
{
    private function multiCard(): string
    {
        return "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:John Doe\r\nEND:VCARD\r\n"
            ."BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Jane Roe\r\nEND:VCARD\r\n";
    }

    /** @test */
    public function it_counts_cards(): void
    {
        $this->assertSame(2, (new VCardContactParser)->count($this->multiCard()));
    }

    /** @test */
    public function it_splits_into_individual_cards(): void
    {
        $rows = iterator_to_array((new VCardContactParser)->rows($this->multiCard()));

        $this->assertCount(2, $rows);
        $this->assertStringContainsString('FN:John Doe', $rows[0]->data['vcard']);
        $this->assertStringContainsString('FN:Jane Roe', $rows[1]->data['vcard']);
        $this->assertStringContainsString('END:VCARD', $rows[0]->data['vcard']);
    }
}
