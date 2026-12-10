@extends('layouts.app')

@section('title', 'Forgot Password')

@section('content')
    <div class="container">
        <div class="auth-wrap">
            <div class="card card-ring auth-card">
                <div class="section-kicker">Account Recovery</div>

                <h1>Forgot <span>Password?</span></h1>

                <p class="auth-description">
                    Please contact your administrator to reset your password.
                </p>

                <div class="note" data-password-reset-info>
                    <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                    For your account's security, passwords are reset by a BrgyHoops administrator.
                    Contact your tournament organizer and give them the email address you registered with.
                </div>

                <a class="auth-back" href="/login">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                    Back to Login
                </a>
            </div>
        </div>
    </div>
@endsection
