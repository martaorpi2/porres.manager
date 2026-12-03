@extends(backpack_view('blank'))

@section('header')
    <section class="header-operation container-fluid animated fadeIn d-flex mb-2 align-items-center d-print-none" bp-section="page-header">
        <h1 class="mb-0" bp-section="page-heading">Asiento de la orden de pago {{ $order->payment_number }}</h1>
        <a href="{{ backpack_url('payment-order/'.$order->id.'/show') }}" class="btn btn-outline-secondary ms-3 ml-3">Volver a la orden de pago</a>
    </section>
@endsection

@section('content')
<div class="row">
    <div class="col-lg-10">
        @include('admin.payment-order.entry-card')
    </div>
</div>
@endsection

@section('after_styles')
<style>
    .invoice-entry-card {
        border: 1px solid #e6e8ee;
        border-left: 4px solid #871f1f;
    }
    .invoice-entry-lines thead th {
        background: #871f1f;
        color: #fff;
    }
</style>
@endsection
