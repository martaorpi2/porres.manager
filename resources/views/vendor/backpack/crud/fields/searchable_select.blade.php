@php
    $field['allows_null'] = $field['allows_null'] ?? $crud->model::isColumnNullable($field['name']);
    $field['value'] = old_empty_or_null($field['name'], '') ?? $field['value'] ?? $field['default'] ?? '';
    $field['options'] = $field['options'] ?? [];
    $placeholder = $field['placeholder'] ?? 'Buscar por código o nombre';
    $selectId = 'searchable-select-'.$field['name'];
@endphp
@include('crud::fields.inc.wrapper_start')
    <label>{!! $field['label'] !!}</label>
    @include('crud::fields.inc.translatable_icon')
    <select
        id="{{ $selectId }}"
        name="{{ $field['name'] }}"
        data-placeholder="{{ $placeholder }}"
        @include('crud::fields.inc.attributes', ['default_class' => 'form-control form-select js-searchable-select'])
        >
        @if ($field['allows_null'])
            <option value=""></option>
        @endif

        @if (count($field['options']))
            @foreach ($field['options'] as $key => $value)
                @if ((string) $key === (string) $field['value'])
                    <option value="{{ $key }}" selected>{{ $value }}</option>
                @else
                    <option value="{{ $key }}">{{ $value }}</option>
                @endif
            @endforeach
        @endif
    </select>

    @if (isset($field['hint']))
        <p class="help-block">{!! $field['hint'] !!}</p>
    @endif
@include('crud::fields.inc.wrapper_end')

@push('crud_fields_styles')
    @once('searchable-select-styles')
        <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
        <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-theme@0.1.0-beta.10/dist/select2-bootstrap.min.css" rel="stylesheet" />
        <style>
            .js-searchable-select + .select2-container {
                width: 100% !important;
            }
            .select2-container--bootstrap .select2-selection--single {
                height: 38px;
                border-color: #d0d5dd;
            }
            .select2-container--bootstrap .select2-selection--single .select2-selection__rendered {
                line-height: 36px;
                color: #1e2a4a;
            }
            .select2-container--bootstrap .select2-selection--single .select2-selection__arrow {
                height: 36px;
            }
            .select2-container--bootstrap .select2-results__option--highlighted[aria-selected] {
                background-color: #871f1f;
            }
            .select2-container--bootstrap .select2-search--dropdown .select2-search__field {
                border-color: #d0d5dd;
            }
        </style>
    @endonce
@endpush

@push('crud_fields_scripts')
    @once('searchable-select-scripts')
        <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
        <script>
            (function () {
                function fold(value) {
                    return String(value || '')
                        .toLowerCase()
                        .normalize('NFD')
                        .replace(/[\u0300-\u036f]/g, '');
                }

                function initSearchableSelects() {
                    if (!window.jQuery || !jQuery.fn.select2) {
                        return;
                    }

                    jQuery('.js-searchable-select').each(function () {
                        var $select = jQuery(this);
                        if ($select.hasClass('select2-hidden-accessible')) {
                            return;
                        }

                        $select.select2({
                            theme: 'bootstrap',
                            placeholder: $select.data('placeholder') || 'Buscar por código o nombre',
                            allowClear: true,
                            width: '100%',
                            language: {
                                noResults: function () { return 'Ninguna cuenta coincide'; },
                                searching: function () { return 'Buscando…'; },
                                inputTooShort: function () { return 'Escribí para buscar'; }
                            },
                            matcher: function (params, data) {
                                if (jQuery.trim(params.term) === '') {
                                    return data;
                                }
                                if (typeof data.text === 'undefined') {
                                    return null;
                                }
                                return fold(data.text).indexOf(fold(params.term)) > -1 ? data : null;
                            }
                        });
                    });
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', initSearchableSelects);
                } else {
                    initSearchableSelects();
                }
            })();
        </script>
    @endonce
@endpush
