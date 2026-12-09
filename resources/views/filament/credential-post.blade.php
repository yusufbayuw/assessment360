{{-- Only validated input parameters pass through Livewire. The controller performs the
     mutation and returns the confidential document in a normal CSRF-protected POST. --}}
<form id="{{ $postId }}" method="post" action="{{ $postUrl }}" hidden x-data
    x-on:assessment-credential-post.window="
        if ($event.detail.target === $el.id) {
            $el.querySelectorAll('[data-post-parameter]').forEach(input => input.remove());
            for (const [key, value] of Object.entries($event.detail.parameters)) {
                for (const item of (Array.isArray(value) ? value : [value])) {
                    if (item === null || item === undefined) continue;
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = Array.isArray(value) ? key + '[]' : key;
                    input.value = item;
                    input.dataset.postParameter = '1';
                    $el.appendChild(input);
                }
            }
            HTMLFormElement.prototype.submit.call($el);
        }
    ">
    @csrf
</form>
