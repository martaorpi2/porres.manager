@if ($crud->hasAccess('create'))
    @php
        $createUrl = url($crud->route.'/create');
        $supplierId = (int) request()->query('supplier_id');
        if ($supplierId > 0) {
            $createUrl .= '?supplier_id='.$supplierId;
        }
    @endphp
    <a href="{{ $createUrl }}" class="btn btn-primary" bp-button="create" data-style="zoom-in">
        <i class="la la-plus"></i> <span>{{ trans('backpack::crud.add') }} {{ $crud->entity_name }}</span>
    </a>
@endif
