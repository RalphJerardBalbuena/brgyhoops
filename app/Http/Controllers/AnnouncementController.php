<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Public list of published announcements (no login needed). Drafts are
 * never shown here.
 */
class AnnouncementController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(Announcement::supported(), 404);

        $tournament = $request->filled('tournament')
            ? Tournament::find($request->integer('tournament'))
            : null;

        $announcements = Announcement::published()
            ->with('tournament:id,name')
            ->when($tournament, fn ($query) => $query->relevantTo($tournament->id))
            ->simplePaginate(10)
            ->withQueryString();

        return view('public.announcements', compact('announcements', 'tournament'));
    }
}
