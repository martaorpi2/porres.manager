@php
    $user = backpack_user();
    $canSee = $user instanceof \App\Models\User && $user->canManageSupplierInvoices();
@endphp
@if($canSee)
<a href="{{ backpack_url('supplier/' . $entry->getKey() . '/cuenta') }}"
   class="btn btn-sm btn-outline-primary"
   data-toggle="tooltip"
   title="Ver facturas y pagos de este proveedor">
    <i class="la la-wallet"></i> Cuenta
</a>
@endif
