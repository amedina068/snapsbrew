<x-dashboard-layout>
  <x-slot name="pageTitle">
    <div class="space-y-2">
      <x-ui.breadcrumb
        :items="[
          ['label' => 'Templates', 'href' => url('templates')],
          ['label' => $template->title, 'href' => url('templates/'.$template->uuid)],
          ['label' => 'Editor', 'current' => true],
        ]"
        :home-url="url('/dashboard')"
      />
      <h1 class="text-lg tracking-wide text-gray-900">Editor</h1>
    </div>
  </x-slot>

  <x-ui.empty-state title="Make a copy to edit this template here" icon="document-duplicate" class="mt-6 max-w-3xl">
    The API or an AI agent wrote this template in a format that this editor cannot save. The copy has the same design, and you can edit it. The original template does not change.
    <x-slot name="actions">
      <form action="/templates" method="POST">
        @csrf
        <input type="hidden" name="template_id" value="{{ $template->id }}">
        <input type="hidden" name="editor" value="1">
        <x-ui.button icon="document-duplicate">Copy and edit</x-ui.button>
      </form>
    </x-slot>
  </x-ui.empty-state>
</x-dashboard-layout>
