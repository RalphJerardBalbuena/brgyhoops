@extends('layouts.app')

@section('title', 'Reset Password')

@section('content')
    <div class="container">
        <div class="auth-wrap">
            <div class="card card-ring auth-card">
                <div class="section-kicker">Account Recovery</div>

                <h1>Reset <span>Password.</span></h1>

                <p class="auth-description">
                    Choose a new password for your BrgyHoops account.
                </p>

                @include('components.alert')

                <form action="{{ route('password.update') }}" method="POST">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">

                    <div class="form-group">
                        <label class="form-label" for="email">Email Address</label>
                        <input
                            class="form-control"
                            id="email"
                            name="email"
                            type="email"
                            value="{{ old('email', $email) }}"
                            autocomplete="email"
                            required
                            autofocus
                        >
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="password">New Password</label>
                        <input
                            class="form-control"
                            id="password"
                            name="password"
                            type="password"
                            autocomplete="new-password"
                            minlength="6"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="password_confirmation">Confirm New Password</label>
                        <input
                            class="form-control"
                            id="password_confirmation"
                            name="password_confirmation"
                            type="password"
                            autocomplete="new-password"
                            minlength="6"
                            required
                        >
                    </div>

                    <button class="button button-primary button-block" type="submit" data-loading-text="Resetting password…">
                        <i class="fa-solid fa-lock" aria-hidden="true"></i>
                        Reset Password
                    </button>
                </form>

                <a class="auth-back" href="{{ route('login') }}">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                    Back to Login
                </a>
            </div>
        </div>
    </div>
@endsection
