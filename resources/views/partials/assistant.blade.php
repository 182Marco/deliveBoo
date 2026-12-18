{{-- AI assistant button and chat for the signed-in frames (partner hub, account pages, backoffice): jsBack/assistant.js mounts into #assistant-root.
     Off (404 on the API) unless AGENT_ENABLED; the site (Vue) has its own mount in App.vue --}}
@auth
    @if (config('agent.enabled'))
        <div id="assistant-root"></div>
        @vite('resources/js/jsBack/assistant.js')
    @endif
@endauth
