@extends('layouts.app')

@section('title', __('New pricing rule'))

@section('content')
    <div>
        <div class="row mb-4">
            <div class="col-12">
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-2">
                        <li class="breadcrumb-item"><a href="{{ route('pricing-rules.index') }}">{{ __('Pricing rules') }}</a></li>
                        <li class="breadcrumb-item active">{{ __('New') }}</li>
                    </ol>
                </nav>
                <h4 class="mb-0">{{ __('New pricing rule') }}</h4>
            </div>
        </div>

        <form action="{{ route('pricing-rules.store') }}" method="POST">
            @csrf
            @honeypot
            <div class="row">
                <div class="col-xl-9">
                    @include('pricing-rules._form')
                    <div class="d-flex gap-2 mb-4">
                        <button type="submit" class="btn btn-primary">{{ __('Create rule') }}</button>
                        <a href="{{ route('pricing-rules.index') }}" class="btn btn-outline-secondary">{{ __('Cancel') }}</a>
                    </div>
                </div>
            </div>
        </form>
    </div>
@endsection
