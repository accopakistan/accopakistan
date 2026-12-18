<x-admin-layout>
    <x-slot name="title">{{ __('Edit Project') }}</x-slot>
    <x-slot name="header"><h1 class="h4 fw-semibold mb-0 font-heading">{{ __('Edit Project') }}: {{ $project->title }}</h1></x-slot>

    <form method="POST" action="{{ route('admin.projects.update', $project) }}" enctype="multipart/form-data">
        @csrf
        @method('put')
        @include('admin.projects._form')
    </form>

    @foreach ($project->getMedia('gallery') as $media)
        <form id="remove-gallery-{{ $media->id }}" action="{{ route('admin.projects.gallery.destroy', [$project, $media->id]) }}" method="POST" onsubmit="return confirm('{{ __('Remove this image from the gallery?') }}')">
            @csrf
            @method('delete')
        </form>
    @endforeach
</x-admin-layout>
