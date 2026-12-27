<?php

namespace Tests\Feature\Contract\Kitchen;

use Tests\Feature\Contract\ContractTestCase;

class OutstandingCreditReportContractTest extends ContractTestCase
{
    public function test_outstanding_credit_report_matches_contract(): void
    {
        $response = $this->scenario->asStaff($this->scenario->manager)->getJson('/api/v1/reports/credits/outstanding');

        $this->assertContract($response, 'GET api/v1/reports/credits/outstanding');
    }

    public function test_outstanding_credit_report_without_a_branch_matches_contract(): void
    {
        $response = $this->scenario->asStaffWithoutBranch($this->scenario->manager)->getJson('/api/v1/reports/credits/outstanding');

        $this->assertContract($response, 'GET api/v1/reports/credits/outstanding', '422-no-branch');
    }

    public function test_outstanding_credit_report_with_an_unknown_sort_matches_contract(): void
    {
        $response = $this->scenario->asStaff($this->scenario->manager)->getJson('/api/v1/reports/credits/outstanding?sort=unknown');

        $this->assertContract($response, 'GET api/v1/reports/credits/outstanding', '422-validation');
    }
}
