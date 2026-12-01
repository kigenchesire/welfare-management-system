<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Resources: PDF documents (constitution, minutes, ...) every signed-in user can read.
 * Files are kept on the private disk and only served to signed-in users.
 * Uploading, editing and removing needs the "resources.manage" permission.
 */
class ResourceController extends Controller
{
    private const DISK = 'local';

    private const PDF_RULES = ['file', 'mimes:pdf', 'mimetypes:application/pdf', 'max:20480']; // 20 MB

    public function index(Request $request)
    {
        $category = $request->input('category');
        $documents = Document::with('uploader')
            ->when($category && isset(Document::CATEGORIES[$category]), fn ($q) => $q->where('category', $category))
            ->latest()->get();

        return view('resources.index', [
            'documents' => $documents,
            'category' => $category,
            'categories' => Document::CATEGORIES,
            'counts' => Document::selectRaw('category, COUNT(*) as total')->groupBy('category')->pluck('total', 'category'),
        ]);
    }

    /** Open the PDF in the browser (inline), or download it with ?download=1. */
    public function show(Request $request, Document $document)
    {
        abort_unless(Storage::disk(self::DISK)->exists($document->path), 404);
        $name = Str::slug($document->title).'.pdf';
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return Storage::disk(self::DISK)->response($document->path, $name, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$name.'"',
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(array_keys(Document::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:255'],
            'file' => array_merge(['required'], self::PDF_RULES),
        ], ['file.mimes' => 'Only PDF documents can be uploaded.', 'file.mimetypes' => 'Only PDF documents can be uploaded.']);

        $file = $request->file('file');
        $doc = Document::create([
            'title' => $data['title'],
            'category' => $data['category'],
            'description' => $data['description'] ?? null,
            'path' => $file->store('documents', self::DISK),
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'size' => $file->getSize(),
            'uploaded_by' => auth()->id(),
        ]);
        AuditLogger::log('resource.uploaded', $doc, null, $doc->only(['title', 'category', 'original_name']));

        return redirect()->route('resources.index')->with('success', '"'.$doc->title.'" uploaded.');
    }

    public function update(Request $request, Document $document)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(array_keys(Document::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:255'],
            'file' => array_merge(['nullable'], self::PDF_RULES),
        ], ['file.mimes' => 'Only PDF documents can be uploaded.', 'file.mimetypes' => 'Only PDF documents can be uploaded.']);

        $document->fill(collect($data)->only(['title', 'category', 'description'])->all());
        if ($request->hasFile('file')) {
            $old = $document->path;
            $file = $request->file('file');
            $document->fill([
                'path' => $file->store('documents', self::DISK),
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'size' => $file->getSize(),
            ]);
            Storage::disk(self::DISK)->delete($old);
        }
        AuditLogger::logChanges('resource.updated', $document);
        $document->save();

        return redirect()->route('resources.index')->with('success', '"'.$document->title.'" updated.');
    }

    public function destroy(Document $document)
    {
        Storage::disk(self::DISK)->delete($document->path);
        AuditLogger::log('resource.deleted', $document, $document->only(['title', 'category', 'original_name']), null);
        $document->delete();

        return redirect()->route('resources.index')->with('success', '"'.$document->title.'" removed.');
    }
}
