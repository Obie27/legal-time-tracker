<?php
use PHPUnit\Framework\TestCase;

final class HelpTest extends TestCase
{
    public function testHelpEntriesAreComplete(): void
    {
        $items = json_decode(file_get_contents(__DIR__ . '/../views/help.json'), true, 512, JSON_THROW_ON_ERROR);
        $ids = array_column($items, 'id');
        $this->assertSame($ids, array_unique($ids));
        foreach ($items as $i) {
            $this->assertContains($i['role'], ['all', 'office', 'partner', 'fee_earner', 'billing_admin']);
            $this->assertNotSame('', trim($i['q'] . $i['a'] . $i['topic']));
            // R10: figures come from Fees via tokens, never typed into the FAQ.
            $this->assertDoesNotMatchRegularExpression('/\bR\s?\d/', $i['a'], $i['id'] . ' hard-codes a rand amount');
            preg_match_all('/\{\{(\w+)\}\}/', $i['a'], $m);
            foreach ($m[1] as $t) {
                $this->assertContains($t, ['hourly', 'vat', 'short_limit', 'page', 'flat', 'rounds'], $i['id'] . " uses unknown token $t");
            }
        }
    }
}
