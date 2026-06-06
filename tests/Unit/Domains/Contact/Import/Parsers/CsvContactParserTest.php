<?php

namespace Tests\Unit\Domains\Contact\Import\Parsers;

use App\Domains\Contact\Import\Parsers\CsvContactParser;
use PHPUnit\Framework\TestCase;

class CsvContactParserTest extends TestCase
{
    /** @test */
    public function it_counts_data_rows_excluding_the_header(): void
    {
        $csv = "name,email,phone\nJohn,john@example.com,1\nJane,jane@example.com,2\n";

        $this->assertSame(2, (new CsvContactParser)->count($csv));
    }

    /** @test */
    public function it_maps_rows_to_normalised_keys(): void
    {
        $csv = "First Name,Email\nJohn,john@example.com\n";

        $rows = iterator_to_array((new CsvContactParser)->rows($csv));

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]->number);
        $this->assertSame('John', $rows[0]->data['first_name']);
        $this->assertSame('john@example.com', $rows[0]->data['email']);
    }

    /** @test */
    public function it_skips_blank_lines(): void
    {
        $csv = "name,email\nJohn,john@example.com\n\n\nJane,jane@example.com\n";

        $this->assertSame(2, (new CsvContactParser)->count($csv));
    }
}
