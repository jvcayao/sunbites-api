<?php

namespace Tests\Feature\Contract\Kitchen;

use Tests\Feature\Contract\ContractTestCase;

class OutstandingCreditHistoryContractTest extends ContractTestCase
{
    private const string ROUTE = 'GET api/v1/reports/credits/outstanding/{student}/history';

    public function test_charged_history_matches_contract(): void
    {
        $response = $this->scenario->asStaff($this->scenario->manager)->getJson($this->historyUrl('charged'));

        $this->assertContract($response, self::ROUTE);
    }

    public function test_paid_history_matches_contract(): void
    {
        $response = $this->scenario->asStaff($this->scenario->manager)->getJson($this->historyUrl('paid'));

        $this->assertContract($response, self::ROUTE, 'ok-paid');
    }

    public function test_history_without_a_branch_matches_contract(): void
    {
        $response = $this->scenario->asStaffWithoutBranch($this->scenario->manager)->getJson($this->historyUrl('charged'));

        $this->assertContract($response, self::ROUTE, '422-no-branch');
    }

    public function test_history_without_a_type_matches_contract(): void
    {
        $response = $this->scenario->asStaff($this->scenario->manager)
            ->getJson("/api/v1/reports/credits/outstanding/{$this->scenario->subscriptionStudent->id}/history");

        $this->assertContract($response, self::ROUTE, '422-validation');
    }

    public function test_other_branch_history_matches_contract(): void
    {
        $response = $this->scenario->asStaff($this->scenario->manager)
            ->getJson("/api/v1/reports/credits/outstanding/{$this->scenario->branchBStudent->id}/history?type=charged");

        $this->assertContract($response, self::ROUTE, 'other-branch');
    }

    private function historyUrl(string $type): string
    {
        return "/api/v1/reports/credits/outstanding/{$this->scenario->subscriptionStudent->id}/history?type={$type}";
    }
}
