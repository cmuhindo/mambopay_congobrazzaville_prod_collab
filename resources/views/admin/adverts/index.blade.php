@extends('layouts.admin')

@section('content')
    <div class="container">
        <h1>Adverts Management</h1>
        <a href="{{ route('dashboard.appadverts.create') }}" class="btn btn-success mb-3">Create New Advert</a>
        @if ($errors->any())
            <div class="alert alert-danger">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if (session('success'))
            <div class="alert alert-success">
                {{ session('success') }}
            </div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger">
                {{ session('error') }}
            </div>
        @endif
        <table class="table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Image</th>
                    <th>Active</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($adverts as $advert)
                    <tr>
                        <td>{{ $advert->id }}</td>
                        <td>{{ $advert->title }}</td>
                        <td><img src="{{ asset($advert->image_path) }}" alt="{{ $advert->title }}" width="100"></td>
                        <td>{{ $advert->is_active ? 'Yes' : 'No' }}</td>
                        <td>
                            <a href="{{ route('dashboard.appadverts.edit', $advert) }}" class="btn btn-warning">Edit</a>
                            <form action="{{ route('dashboard.appadverts.destroy', $advert) }}" method="POST" style="display:inline;">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-danger" onclick="return confirm('Are you sure?')">Delete</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        {{ $adverts->links() }}
    </div>
@endsection