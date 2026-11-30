<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Docs;
use Illuminate\View\View;

class DocsController extends Controller
{
    public function show(string $page = 'overview'): View
    {
        $document = Docs::render($page);

        abort_if($document === null, 404);

        return view('admin.docs', ['page' => $page, 'document' => $document, 'pages' => Docs::PAGES]);
    }
}
