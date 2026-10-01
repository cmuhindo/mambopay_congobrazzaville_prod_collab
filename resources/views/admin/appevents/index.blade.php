@extends('layouts.admin')

@section('content')
    <div class="container">
        <h1>Events Management</h1>
        <a href="{{ route('dashboard.appevents.create') }}" class="btn btn-success mb-3">Create New Event</a>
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
                @foreach($events as $event)
                    <tr>
                        <td>{{ $event->id }}</td>
                        <td>{{ $event->title }}</td>
                        <td><img src="{{ asset($event->image_path) }}" alt="{{ $event->title }}" width="100"></td>
                        <td>{{ $event->is_active ? 'Yes' : 'No' }}</td>
                        <td>
                            <a href="{{ route('dashboard.appevents.edit', $event) }}" class="btn btn-warning">Edit</a>
                            <form action="{{ route('dashboard.appevents.destroy', $event) }}" method="POST" style="display:inline;">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-danger" onclick="return confirm('Are you sure?')">Delete</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        {{ $events->links() }}
    </div>
@endsection