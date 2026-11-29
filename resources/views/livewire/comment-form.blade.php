<section aria-labelledby="comments-title">
    <h2 id="comments-title" class="h4 mb-3">Comments ({{ $comments->count() }})</h2>

    @foreach($comments as $comment)
        <div class="comment py-3">
            <strong>{{ $comment->author }}</strong>
            <p class="mb-0">{{ $comment->body }}</p>
        </div>
    @endforeach

    @if (session('comment-status'))
        <div class="alert alert-success mt-3" role="status">{{ session('comment-status') }}</div>
    @endif

    <form wire:submit="save" class="mt-4">
        <div class="mb-3">
            <label for="comment-author" class="form-label">Name</label>
            <input id="comment-author" type="text" wire:model="author" class="form-control @error('author') is-invalid @enderror" maxlength="60">
            @error('author') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <label for="comment-body" class="form-label">Comment</label>
            <textarea id="comment-body" wire:model="body" rows="3" class="form-control @error('body') is-invalid @enderror" maxlength="1000"></textarea>
            @error('body') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <button type="submit" class="btn btn-primary text-uppercase" wire:loading.attr="disabled">Post comment</button>
    </form>
</section>
