<?php

use App\Models\User;

it('renders every menu item, with a log out in the menu for small screens', function () {
    $observer = User::factory()->create();

    $html = $this->actingAs($observer)->get('/')->assertOk()->getContent();
    $responsive = substr($html, strpos($html, 'Responsive Navigation Menu'));

    // A component tag Blade did not compile (for example because of nested quotes in an attribute) shows nothing in the browser
    expect($html)->not->toMatch('/<x-[\w.-]+/')
        ->and($responsive)->toContain('href="' . route('logout') . '"')
        ->and($responsive)->toContain('Log out');
});

it('has all sessions and the observing lists in the View menu for small screens', function () {
    $responsive = function () {
        $html = $this->get('/')->assertOk()->getContent();

        return substr($html, strpos($html, 'Responsive Navigation Menu'));
    };
    $sessions = 'href="' . route('session.all') . '"';
    $lists = 'href="' . route('observing-lists.discover') . '"';

    // As in the menu for large screens, guests do not get the sessions
    expect($responsive->call($this))->toContain($lists)->not->toContain($sessions);

    $this->actingAs($this->createUserAndAssignToTeam('Observers'));
    $menu = $responsive->call($this);
    $menu = substr($menu, 0, strpos($menu, 'Popular sessions'));
    expect($menu)->toContain($sessions)
        ->and($responsive->call($this))->toContain($lists);
});
