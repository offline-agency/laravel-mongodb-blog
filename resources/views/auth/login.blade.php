@extends('layouts.auth')

@section('content')
    <div class="row justify-content-center">
        <div class="col-xl-9 col-lg-11">
            <div class="card border-0 shadow-lg my-5 overflow-hidden">
                <div class="row g-0">
                    <div class="col-lg-6 d-none d-lg-block login-visual"></div>
                    <div class="col-lg-6">
                        <div class="p-5">
                            <h1 class="h4 text-center mb-2">Welcome back!</h1>
                            @if (app()->isLocal())
                                <p class="text-center small text-secondary mb-4">Seeded demo login: <code>test@test.com</code> / <code>demo</code></p>
                            @endif
                            <form method="POST" action="{{ route('login') }}">
                                @csrf
                                <div class="mb-3">
                                    <label for="email" class="form-label">Email</label>
                                    <input type="email" name="email" id="email" value="{{ old('email') }}"
                                           class="form-control @error('email') is-invalid @enderror" autocomplete="email" autofocus required>
                                    @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                                <div class="mb-3">
                                    <label for="password" class="form-label">Password</label>
                                    <input type="password" name="password" id="password"
                                           class="form-control @error('password') is-invalid @enderror" autocomplete="current-password" required>
                                    @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="remember" id="remember" @checked(old('remember'))>
                                    <label class="form-check-label" for="remember">{{ __('Remember Me') }}</label>
                                </div>
                                <button type="submit" class="btn btn-primary w-100">{{ __('Login') }}</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
