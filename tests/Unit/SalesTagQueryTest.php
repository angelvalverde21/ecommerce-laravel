<?php

namespace Tests\Unit;

use App\Services\Shopify\SalesTagQuery;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SalesTagQueryTest extends TestCase
{
    public function test_multiple_tags_are_trimmed_deduplicated_and_combined_with_or(): void
    {
        $this->assertSame('(tag:"JENNIFER" OR tag:"VENTA JENNIFER")', SalesTagQuery::build(' JENNIFER, VENTA JENNIFER, ,JENNIFER,'));
        $this->assertSame('(tag:"MARIA" OR tag:"VENTA MARIA")', SalesTagQuery::build('MARIA, VENTA MARIA'));
    }

    public function test_single_tag_and_note_matching_remain_supported(): void
    {
        $this->assertSame('(tag:"MARIA")', SalesTagQuery::build('MARIA'));
        $this->assertSame('(tag:"MARIA" OR note:"MARIA" OR tag:"VENTA MARIA" OR note:"VENTA MARIA")', SalesTagQuery::build('MARIA, VENTA MARIA', true));
    }

    public function test_quotes_and_backslashes_are_escaped_and_graphql_encoding_round_trips(): void
    {
        $query = SalesTagQuery::build('VENTA "MARIA" \\');
        $this->assertSame('(tag:"VENTA \\"MARIA\\" \\\\")', $query);
        $this->assertSame($query, json_decode(json_encode($query, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_empty_tags_cannot_produce_an_unfiltered_search(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SalesTagQuery::build(' , , ');
    }
}
