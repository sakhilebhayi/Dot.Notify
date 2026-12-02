<?php

namespace App\Http\Controllers;

use App\Models\NotifySuppression;
use App\Models\Team;
use App\Services\Notify\NotifyEventCatalogue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * EA-3 (E-01): GET shows what the link would stop and asks; POST records it. A GET never changes anything (mail
 * scanners open links). `scope=company` stops every email from that company through Dot.Notify; otherwise only that
 * kind of notice (the event, or its catalogue family). Security notices are never stopped.
 */
class UnsubscribeController extends Controller
{
    public function __invoke(Request $request, NotifyEventCatalogue $catalogue): Response
    {
        $hash = (string) $request->query('h');
        $team = Team::find((int) $request->query('t'));
        $event = (string) $request->query('e', '');

        abort_unless(preg_match('/^[a-f0-9]{64}$/', $hash) === 1 && $team !== null, 404);

        $definition = $event !== '' ? $catalogue->find($event) : null;
        $kind = $definition['event'] ?? $event;
        // An event outside the catalogue has no friendly name; never show its raw identifier.
        $label = $definition['label'] ?? 'these';

        $view = ['company' => $team->name, 'label' => $label, 'done' => null, 'action' => $request->fullUrl()];

        if ($request->isMethod('post')) {
            $everything = $request->input('scope') === 'company';
            NotifySuppression::record($hash, $team->id, $everything ? '' : $kind, 'unsubscribed');
            $view['done'] = $everything ? 'company' : 'kind';
        }

        return response()->view('unsubscribe.show', $view)->header('X-Robots-Tag', 'noindex');
    }
}
