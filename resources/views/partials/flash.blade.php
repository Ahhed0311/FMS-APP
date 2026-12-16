{{-- Flash messages for the user screens; they fade out after a few seconds. --}}
@foreach (['success' => 'alert-success', 'error' => 'alert-danger'] as $key => $class)
    @if (session($key))
        <div class="alert {{ $class }} alert-dismissible js-flash" role="alert">
            {{ session($key) }}
            <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span>&times;</span></button>
        </div>
    @endif
@endforeach

<script>
    setTimeout(function() {
        document.querySelectorAll('.js-flash').forEach(function(box) {
            box.style.transition = 'opacity 0.5s ease';
            box.style.opacity = '0';
            setTimeout(() => box.remove(), 500);
        });
    }, 4000);
</script>
