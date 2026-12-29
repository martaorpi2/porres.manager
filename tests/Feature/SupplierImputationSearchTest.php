<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\Supplier;
use App\Models\SuppliersHeading;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SupplierImputationSearchTest extends TestCase
{
    use DatabaseTransactions;

    public function test_supplier_create_and_edit_forms_include_a_searchable_imputation_select(): void
    {
        $user = User::query()->get()->first();
        $this->assertNotNull($user);

        $create = $this->actingAs($user, 'backpack')->get('/admin/supplier/create');
        $create->assertOk();
        $create->assertSee('Imputación contable');
        $create->assertSee('js-searchable-select', false);
        $create->assertSee('Buscar por código o nombre');
        $create->assertSee('select2.min.js', false);

        $headingId = SuppliersHeading::query()->value('id');
        $this->assertNotNull($headingId);

        $account = AccountingAccount::query()
            ->where('is_active', true)
            ->where('is_grouping', false)
            ->orderBy('code')
            ->first();

        $suffix = uniqid();
        $supplier = Supplier::query()->create([
            'company_name' => 'Proveedor buscador '.$suffix,
            'cuit' => '30'.$suffix,
            'supplier_heading_id' => $headingId,
            'accounting_account_id' => $account?->id,
        ]);

        $edit = $this->actingAs($user, 'backpack')->get('/admin/supplier/'.$supplier->id.'/edit');
        $edit->assertOk();
        $edit->assertSee('js-searchable-select', false);
        $edit->assertSee('Buscar por código o nombre');
        if ($account) {
            $edit->assertSee($account->identifying_label);
        }
    }
}
