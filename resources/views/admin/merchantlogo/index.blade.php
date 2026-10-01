@extends('layouts.admin')

@section('content')
<div class="container">
    <h1 class="mb-4">Merchant Logo Management</h1>
    <a href="{{ route('dashboard.merchantlogo.create') }}" class="btn btn-success mb-3">Upload New Logo</a>

    <!-- Session Messages -->
    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            {{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    <!-- Merchants Table -->
    <div class="card">
        <div class="card-body">
            <table class="table table-hover table-bordered">
                <thead class="table-dark">
                    <tr>
                        <th>ID</th>
                        <th>Merchant Name</th>
                        <th>Logo</th>
                        <th>Active</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($merchants as $merchant)
                        <tr>
                            <td>{{ $merchant->id }}</td>
                            <td>{{ $merchant->merchant_name }}</td>
                            <td>
                                @if ($merchant->logo_url)
                                    <img src="{{ asset($merchant->logo_url) }}" alt="{{ $merchant->merchant_name }}" class="img-thumbnail" style="max-width: 100px; height: auto;">
                                @else
                                    <span class="text-muted">No logo</span>
                                @endif
                            </td>
                            <td>
                                {{ $merchant->status ?? 'N/A' }}
                            </td>
                            <td>
                                <a href="#" class="btn btn-sm btn-warning">Edit</a> 
                                <!-- <a href="{{ route('dashboard.merchantlogo.edit', $merchant->id) }}" class="btn btn-sm btn-warning">Edit</a> -->
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center">No merchants found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            <div class="mt-3">
                {{ $merchants->links('pagination::bootstrap-5') }}
            </div>
        </div>
    </div>
</div>
@endsection