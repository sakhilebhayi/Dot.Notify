<?php

namespace Tests\Unit;

use App\Services\Notify\RuleConditions;
use PHPUnit\Framework\TestCase;

/**
 * EA-8 (F-02): a rule's conditions test the event's own values; every condition must hold.
 */
class RuleConditionsTest extends TestCase
{
    public function test_no_conditions_always_pass(): void
    {
        $this->assertTrue(RuleConditions::pass(null, ['amount' => 1]));
        $this->assertTrue(RuleConditions::pass([], []));
    }

    public function test_equality_is_case_insensitive_and_a_list_means_one_of(): void
    {
        $this->assertTrue(RuleConditions::pass(['status' => 'Overdue'], ['status' => 'overdue']));
        $this->assertFalse(RuleConditions::pass(['status' => 'paid'], ['status' => 'overdue']));
        $this->assertTrue(RuleConditions::pass(['status' => ['paid', 'overdue']], ['status' => 'overdue']));
        $this->assertFalse(RuleConditions::pass(['status' => ['paid']], ['status' => 'overdue']));
    }

    public function test_numeric_operators(): void
    {
        $values = ['amount' => '150.50'];

        $this->assertTrue(RuleConditions::pass(['amount_gt' => 100], $values));
        $this->assertTrue(RuleConditions::pass(['amount_gte' => 150.5], $values));
        $this->assertFalse(RuleConditions::pass(['amount_lt' => 100], $values));
        $this->assertTrue(RuleConditions::pass(['amount_lte' => 200, 'amount_gt' => 100], $values));
        $this->assertFalse(RuleConditions::pass(['amount_lte' => 200, 'amount_gt' => 160], $values));
        $this->assertTrue(RuleConditions::pass(['amount_not' => 99], $values));
    }

    public function test_a_missing_or_non_numeric_field_holds_the_event_back(): void
    {
        $this->assertFalse(RuleConditions::pass(['amount_gt' => 100], []));
        $this->assertFalse(RuleConditions::pass(['amount_gt' => 100], ['amount' => 'lots']));
        $this->assertFalse(RuleConditions::pass(['status' => 'x'], []));
    }

    public function test_a_field_that_really_ends_in_an_operator_name_is_an_equality_test(): void
    {
        $this->assertTrue(RuleConditions::pass(['score_gt' => 5], ['score_gt' => 5]));
    }

    public function test_dotted_keys_reach_nested_values(): void
    {
        $this->assertTrue(RuleConditions::pass(['invoice.total_gt' => 10], ['invoice' => ['total' => 20]]));
    }
}
