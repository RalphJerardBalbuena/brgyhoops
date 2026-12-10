<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Tournament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin management of in-app announcements: create, edit, publish or keep
 * as draft, and delete. Routes are in the admin-only group; each action
 * also checks the role, like the other admin controllers.
 */
class AdminAnnouncementController extends Controller
{
    private function authorizeAdmin(): void
    {
        abort_unless(
            auth()->check() && auth()->user()->role === 'admin',
            403,
            'Access denied. Administrators only.'
        );
        abort_unless(Announcement::supported(), 404);
    }

    public function index(): View
    {
        $this->authorizeAdmin();

        $announcements = Announcement::with('tournament')
            ->orderByRaw("CASE WHEN status = 'draft' THEN 0 ELSE 1 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->simplePaginate(15);

        return view('admin.announcements.index', compact('announcements'));
    }

    public function create(): View
    {
        $this->authorizeAdmin();

        return view('admin.announcements.create', ['tournaments' => $this->tournaments()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $announcement = new Announcement($this->validated($request));
        $announcement->created_by = $request->user()->id;
        $this->stampPublication($announcement);
        $announcement->save();

        return redirect()
            ->route('admin.announcements.index')
            ->with('success', $announcement->isPublished() ? 'Announcement published.' : 'Announcement saved as a draft.');
    }

    public function edit(Announcement $announcement): View
    {
        $this->authorizeAdmin();

        return view('admin.announcements.edit', [
            'announcement' => $announcement,
            'tournaments' => $this->tournaments(),
        ]);
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->authorizeAdmin();

        $announcement->fill($this->validated($request));
        $this->stampPublication($announcement);
        $announcement->save();

        return redirect()
            ->route('admin.announcements.index')
            ->with('success', 'Announcement updated.');
    }

    public function destroy(Announcement $announcement): RedirectResponse
    {
        $this->authorizeAdmin();

        $announcement->delete();

        return redirect()
            ->route('admin.announcements.index')
            ->with('success', 'Announcement deleted.');
    }

    /**
     * @return array{title: string, body: string, status: string, tournament_id: int|null}
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
            'status' => ['required', Rule::in(array_keys(Announcement::STATUSES))],
            'tournament_id' => ['nullable', 'integer', Rule::exists('tournaments', 'id')],
        ], [
            'body.required' => 'Please write the announcement message.',
            'tournament_id.exists' => 'Choose a tournament from the list, or leave it as a general announcement.',
        ]);

        $validated['tournament_id'] = $validated['tournament_id'] ?? null;

        return $validated;
    }

    /**
     * Published announcements keep their first publication time; returning
     * one to draft clears it, so republishing dates it anew.
     */
    private function stampPublication(Announcement $announcement): void
    {
        if ($announcement->isPublished()) {
            $announcement->published_at ??= now();
        } else {
            $announcement->published_at = null;
        }
    }

    private function tournaments()
    {
        return Tournament::orderByDesc('start_date')->orderBy('name')->get(['id', 'name']);
    }
}
