<?php

namespace App\Http\Controllers;

use App\Models\Template;
use App\Support\TemplateSizes;
use Illuminate\Support\Facades\Auth;

class TemplateEditorController extends Controller
{
    public function edit($templateUuid)
    {
        $template = Template::query()
            ->where('company_id', Auth::user()->company_id)
            ->uuid($templateUuid)
            ->firstOrFail();

        // The browser editor cannot save this template. Say it now, before the
        // person changes something and loses the work.
        if ($template->editor_schema_version !== null) {
            return view('templates.editor-unavailable', ['template' => $template]);
        }

        return view('templates.editor', [
            'template' => $template,
            'templateSizes' => TemplateSizes::grouped(),
        ]);
    }
}
