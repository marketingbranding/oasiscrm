<?php

namespace Tests\Feature;

use App\Http\Requests\Crm\StoreSalesLeadRequest;
use App\Http\Requests\Crm\UpdateSalesLeadRequest;
use App\Models\SalesLead;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

class SalesLeadPhoneValidationTest extends TestCase
{
    public function test_interactive_create_and_edit_require_a_phone_number(): void
    {
        $storeRules = (new StoreSalesLeadRequest)->rules();
        $updateRules = (new UpdateSalesLeadRequest)->rules();

        $this->assertContains('required', $storeRules['phone']);
        $this->assertContains('required', $updateRules['phone']);
    }

    /** BR-04: create Sales tidak boleh menyimpan Lead tanpa metadata sumber akuisisi. */
    public function test_br04_sales_create_requires_source_platform_and_campaign_name(): void
    {
        $rules = (new StoreSalesLeadRequest)->rules();

        foreach (['source', 'platform', 'campaign_name'] as $field) {
            $this->assertContains('required', $rules[$field], $field);
        }
    }

    /** BR-04: update Lead tetap wajib menyertakan metadata sumber akuisisi. */
    public function test_br04_existing_lead_update_requires_source_platform_and_campaign_name(): void
    {
        $lead = new SalesLead;
        $request = Request::create('/crm/sales-leads/1', 'PATCH');
        $route = new Route('PATCH', '/crm/sales-leads/{sales_lead}', []);
        $route->bind($request);
        $route->setParameter('sales_lead', $lead);
        $request->setRouteResolver(fn () => $route);
        $form = UpdateSalesLeadRequest::createFrom($request);

        $rules = $form->rules();

        foreach (['source', 'platform', 'campaign_name'] as $field) {
            $this->assertContains('required', $rules[$field], $field);
            $this->assertNotContains('sometimes', $rules[$field], $field);
        }
    }
}
