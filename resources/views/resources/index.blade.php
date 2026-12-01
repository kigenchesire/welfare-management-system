@extends('layouts.app')
@section('title', 'Resources')
@section('subtitle', 'Group documents: constitution, meeting minutes, policies and more.')

@php($canManage = auth()->user()->can('resources.manage'))

@section('actions')
    @if($canManage)
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#uploadModal"><i class="bi bi-upload me-1"></i>Upload document</button>
    @endif
@endsection

@section('content')
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
    <li class="nav-item"><a class="nav-link {{ !$category ? 'active' : '' }}" href="{{ route('resources.index') }}">All <span class="badge text-bg-light ms-1">{{ $counts->sum() }}</span></a></li>
    @foreach($categories as $k => $label)
        @if($counts[$k] ?? 0)
            <li class="nav-item"><a class="nav-link {{ $category === $k ? 'active' : '' }}" href="{{ route('resources.index', ['category' => $k]) }}">{{ $label }} <span class="badge text-bg-light ms-1">{{ $counts[$k] }}</span></a></li>
        @endif
    @endforeach
</ul>

<div class="row g-3">
    @forelse($documents as $d)
        <div class="col-md-6 col-xl-4">
            <div class="card h-100 resource-card">
                <div class="card-body d-flex gap-3">
                    <div class="resource-icon"><i class="bi bi-file-earmark-pdf"></i></div>
                    <div class="flex-grow-1 min-w-0">
                        <a href="{{ route('resources.show', $d) }}" target="_blank" rel="noopener" class="fw-semibold text-decoration-none d-block text-truncate" title="{{ $d->title }}" data-no-loader>{{ $d->title }}</a>
                        <div class="small text-muted">{{ $d->category_label }} &middot; {{ $d->size_label }} &middot; {{ $d->created_at->format('d M Y') }}</div>
                        @if($d->description)<div class="small mt-1">{{ $d->description }}</div>@endif
                    </div>
                </div>
                <div class="card-footer bg-white d-flex flex-wrap gap-2">
                    <a href="{{ route('resources.show', $d) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary" data-no-loader><i class="bi bi-eye me-1"></i>Open</a>
                    <a href="{{ route('resources.show', ['document' => $d, 'download' => 1]) }}" class="btn btn-sm btn-light" data-no-loader><i class="bi bi-download me-1"></i>Download</a>
                    <button type="button" class="btn btn-sm btn-light js-copy-link" data-link="{{ route('resources.show', $d) }}"><i class="bi bi-link-45deg me-1"></i>Copy link</button>
                    @if($canManage)
                        <button type="button" class="btn btn-sm btn-light ms-auto js-edit" title="Edit"
                                data-action="{{ route('resources.update', $d) }}" data-title="{{ $d->title }}" data-category="{{ $d->category }}" data-description="{{ $d->description }}"><i class="bi bi-pencil"></i></button>
                        <form method="POST" action="{{ route('resources.destroy', $d) }}" data-confirm="Remove &quot;{{ $d->title }}&quot;? Members will no longer see it.">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-light text-danger" title="Remove"><i class="bi bi-trash"></i></button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    @empty
        <div class="col-12">
            <div class="card"><div class="empty-state">
                <i class="bi bi-folder2-open fs-2 d-block mb-2"></i>
                No documents yet.@if($canManage) Use <strong>Upload document</strong> to add the constitution, minutes and other files.@endif
            </div></div>
        </div>
    @endforelse
</div>

@if($canManage)
    {{-- Upload --}}
    <div class="modal fade" id="uploadModal" tabindex="-1">
        <div class="modal-dialog">
            <form method="POST" action="{{ route('resources.store') }}" enctype="multipart/form-data" class="modal-content">
                @csrf
                <input type="hidden" name="_form" value="upload">
                <div class="modal-header"><h5 class="modal-title">Upload document</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    @include('resources._fields', ['doc' => null])
                    <div class="mt-3">
                        <label class="form-label" for="file">PDF file <span class="text-danger">*</span></label>
                        <input type="file" name="file" id="file" class="form-control" accept="application/pdf,.pdf" required>
                        <div class="form-text">PDF only, up to 20 MB.</div>
                    </div>
                </div>
                <div class="modal-footer"><button class="btn btn-primary">Upload</button></div>
            </form>
        </div>
    </div>

    {{-- Edit --}}
    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog">
            <form method="POST" action="" enctype="multipart/form-data" class="modal-content" id="editForm">
                @csrf @method('PUT')
                <div class="modal-header"><h5 class="modal-title">Edit document</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    @include('resources._fields', ['doc' => null, 'prefix' => 'edit_'])
                    <div class="mt-3">
                        <label class="form-label" for="edit_file">Replace PDF <span class="text-muted small">(optional)</span></label>
                        <input type="file" name="file" id="edit_file" class="form-control" accept="application/pdf,.pdf">
                    </div>
                </div>
                <div class="modal-footer"><button class="btn btn-primary">Save changes</button></div>
            </form>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script>
(function () {
    document.addEventListener('click', function (e) {
        var copy = e.target.closest('.js-copy-link');
        if (copy) {
            var link = copy.getAttribute('data-link');
            var done = function () { var t = copy.innerHTML; copy.innerHTML = '<i class="bi bi-check2 me-1"></i>Copied'; setTimeout(function () { copy.innerHTML = t; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(link).then(done);
            else { window.prompt('Copy this link:', link); }
        }
        var edit = e.target.closest('.js-edit');
        if (edit) {
            var f = document.getElementById('editForm');
            f.action = edit.dataset.action;
            f.querySelector('[name=title]').value = edit.dataset.title || '';
            f.querySelector('[name=category]').value = edit.dataset.category || 'other';
            f.querySelector('[name=description]').value = edit.dataset.description || '';
            f.querySelector('[name=file]').value = '';
            bootstrap.Modal.getOrCreateInstance(document.getElementById('editModal')).show();
        }
    });
    @if($canManage && $errors->any() && old('_form') === 'upload')
        bootstrap.Modal.getOrCreateInstance(document.getElementById('uploadModal')).show();
    @endif
})();
</script>
@endpush
