{{-- Title / category / description fields for a resource document. --}}
@php($p = $prefix ?? '')
<div class="mb-3">
    <label class="form-label" for="{{ $p }}title">Document name <span class="text-danger">*</span></label>
    <input type="text" name="title" id="{{ $p }}title" class="form-control" maxlength="150" required placeholder="e.g. Group Constitution 2026" value="{{ $p ? '' : old('title') }}">
</div>
<div class="mb-3">
    <label class="form-label" for="{{ $p }}category">Category</label>
    <select name="category" id="{{ $p }}category" class="form-select">
        @foreach(\App\Models\Document::CATEGORIES as $k => $label)
            <option value="{{ $k }}" @selected(!$p && old('category', 'other') === $k)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<div>
    <label class="form-label" for="{{ $p }}description">Short description <span class="text-muted small">(optional)</span></label>
    <input type="text" name="description" id="{{ $p }}description" class="form-control" maxlength="255" value="{{ $p ? '' : old('description') }}">
</div>
