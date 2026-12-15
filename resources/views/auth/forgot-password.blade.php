@extends('layouts.app')

@section('title', 'Forgot Password')

@section('content')
    <div class="container">
        <div class="auth-wrap">
            <div class="card card-ring auth-card">
                <div class="section-kicker">Account Recovery</div>

                <h1>Forgot <span>Password?</span></h1>

                <p class="auth-description">
                    Enter the email address linked to your account and we will send you a password reset link.
                </p>

                @include('components.alert')

                <form action="{{ route('password.email') }}" method="POST">
                    @csrf

                    <div class="form-group">
                        <label class="form-label" for="email">Email Address</label>
                        <input
                            class="form-control"
                            id="email"
                            name="email"
                            type="email"
                            value="{{ old('email') }}"
                            placeholder="Enter your email address"
                            autocomplete="email"
                            required
                            autofocus
                        >
                    </div>

                    <button class="button button-primary button-block" type="submit" data-loading-text="Sending link…">
                        <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                        Send Password Reset Link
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
