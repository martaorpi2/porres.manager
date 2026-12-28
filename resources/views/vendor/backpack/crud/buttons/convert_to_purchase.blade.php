@php
    $hasAccess = $crud->hasAccess('show', $entry);
    $notConverted = ! $entry->isFullyConverted();
    
    // Verificar si el estado es "entregada_totalmente" (no se puede convertir)
    $isFullyDelivered = $entry->status === 'entregada_totalmente';
    
    // Verificar si el usuario tiene el rol role_personal (no puede convertir)
    $user = backpack_user();
    $isPersonal = $user && $user->hasRole('role_personal', 'backpack');
    
    // Verificar si el usuario es role_responsable_area (puede convertir solo solicitudes de su área)
    $isResponsableArea = $user && $user->hasResponsableAreaOrInstituteAuthorityRole();
    $canAccessThisRequest = false;
    
    if ($isResponsableArea) {
        // Solo puede convertir si la solicitud pertenece a un área donde el usuario es responsable
        // NO puede convertir solicitudes que él creó para otras áreas
        $userAreas = \App\Models\ResponsibilityArea::where('responsible_user_id', $user->id)->pluck('id');
        if ($entry->area_id && $userAreas->contains($entry->area_id)) {
            $canAccessThisRequest = true;
        }
    }
    
    // La solicitud general ya no carga productos: se pueden convertir siempre que no esté cerrada.
    $hasInsufficientStock = true;
    
    // Para role_responsable_area, permitir convertir si tiene acceso a la solicitud (aunque tenga stock suficiente)
    // Para otros roles, solo si hay productos sin suficiente stock
    $canConvertByStock = $hasInsufficientStock || ($isResponsableArea && $canAccessThisRequest);
    
    // Solo mostrar el botón si no está convertida, no está totalmente entregada, tiene acceso, 
    // (hay productos sin suficiente stock O es responsable de área con acceso) y el usuario NO es role_personal
    $canConvert = $hasAccess && $notConverted && !$isFullyDelivered && $canConvertByStock && !$isPersonal;
@endphp

@if ($canConvert)
    <a href="{{ backpack_url('purchase-request/create?converted_from=' . $entry->getKey()) }}" 
       class="btn btn-sm btn-success" 
       data-toggle="tooltip" 
       title="Convertir a Solicitud de Compra">
        <i class="la la-exchange-alt"></i> <span>Convertir</span>
    </a>
@endif
