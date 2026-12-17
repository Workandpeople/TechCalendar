<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\PortalTeamRequest;
use App\Services\Crm\PortalTeam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PortalTeamController extends Controller
{
    public function index(Request $request, PortalTeam $team): View
    {
        return view('client.team.index', [
            'members' => $team->members($request->user())->orderBy('last_name')->orderBy('id')->paginate(15),
        ]);
    }

    public function form(Request $request, PortalTeam $team, ?int $member = null): View
    {
        return view('client.team.form', [
            ...$team->options($request->user()),
            'member' => $member === null ? null : $team->members($request->user())->findOrFail($member),
        ]);
    }

    public function save(PortalTeamRequest $request, PortalTeam $team, ?int $member = null): RedirectResponse
    {
        $team->save($request->user(), $request->validated(), $member);

        return redirect()->route('client.team.index')->with('status', $request->filled('password')
            ? 'Accès enregistré. Transmettez le mot de passe temporaire par un canal sécurisé. Il devra être changé à la connexion. Aucun e-mail envoyé.'
            : 'Les modifications sont enregistrées.');
    }
}
