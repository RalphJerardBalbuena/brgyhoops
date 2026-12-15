@extends('layouts.app')

@section('title', 'My Profile')

@section('content')
    <x-page-header
        kicker="Player"
        icon="fa-id-card"
        title="My"
        highlight="Profile"
        description="Your birthdate is used only to check tournament age requirements. It is never shown publicly."
    />

    <div class="page-body">
        <div class="container-narrow">
            @include('partials.flash')

            <form method="POST" action="{{ route('player.profile.update') }}" class="card form-card">
                @csrf
                @method('PUT')

                <div class="form-grid">
                    <div class="field field-full">
                        <label>Name</label>
                        <div>{{ $player->name }}</div>
                    </div>

                    <div class="field field-full @error('birthdate') has-error @enderror">
                        <label for="birthdate"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Birthdate *</label>
                        <input id="birthdate" name="birthdate" type="date" required
                            max="{{ now()->subDay()->format('Y-m-d') }}"
                            value="{{ old('birthdate', $player->birthdate?->format('Y-m-d')) }}">
                        @error('birthdate') <div class="field-error">{{ $message }}</div> @enderror
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="button button-primary" data-loading-text="Saving…">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Save
                    </button>
                </div>
            </form>
        </div>
    </div>
@endsection
