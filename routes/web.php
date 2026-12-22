<?php

use App\Http\Controllers\DiscordAuthController;
use App\Http\Controllers\DiscordInteractionController;
use App\Http\Controllers\EnquiryController;
use App\Http\Controllers\GalleryController;
use App\Http\Controllers\ManageLineUpController;
use App\Http\Controllers\ManageRaceEventController;
use App\Http\Controllers\ParticipationController;
use App\Http\Controllers\RaceResultController;
use App\Http\Controllers\SimulatorController;
use App\Http\Controllers\StintPlanController;
use App\Http\Controllers\TeamEventController;
use App\Services\InstagramFeed;
use App\Services\TeamEvents\TeamAccess;
use Illuminate\Support\Facades\Route;

$drivers = fn () => collect([
    ['slug' => 'hayden-sweet', 'name' => 'Hayden Sweet', 'number' => '29', 'role' => 'Team Manager', 'country' => 'United Kingdom', 'image' => null, 'bio' => 'Father of two by day and sim racer by night. A GT3 specialist chasing precision, clean overtakes and the perfect lap.'],
    ['slug' => 'stijn-donckerwolke', 'name' => 'Stijn Donckerwolke', 'number' => '51', 'role' => 'Esports Driver', 'country' => 'Belgium', 'image' => null, 'bio' => 'Stijn’s two passions are sim racing and cycling.'],
    ['slug' => 'mitchell-sterrenberg', 'name' => 'Mitchell Sterrenberg', 'number' => '27', 'role' => 'Team Manager', 'country' => 'Netherlands', 'image' => null, 'bio' => 'A software developer and racer who feels at home in GT3 and LMP2 machinery—with a soft spot for Japanese cars.'],
    ['slug' => 'lukas-james', 'name' => 'Lukas James', 'number' => '17', 'role' => 'Esports Driver', 'country' => 'USA', 'image' => null, 'bio' => 'Toga Racing esports driver, competing as car number 17.'],
    ['slug' => 'konrad-wasowicz', 'name' => 'Konrad Wasowicz', 'number' => '12', 'role' => 'Academy Driver', 'country' => 'Poland', 'image' => null, 'bio' => 'An academy driver balancing school and racing, with a focus on GT3 and Hypercars in iRacing.'],
    ['slug' => 'lukas-kuthe', 'name' => 'Lukas Küthe', 'number' => '63', 'role' => 'Academy Driver', 'country' => 'Austria', 'image' => null, 'bio' => 'The team’s Austrian academy driver, focused on improving and achieving ambitious goals.'],
    ['slug' => 'troy-fraser-mcgonigal', 'name' => 'Troy-Fraser McGonigal', 'number' => '—', 'role' => 'Racing Driver', 'country' => 'United Kingdom', 'image' => null, 'bio' => 'Serving soldier, Army karter, guitar player and Oasis fan. If you aren’t first, you’re last.'],
    ['slug' => 'jordan-mcgonigal', 'name' => 'Jordan McGonigal', 'number' => '—', 'role' => 'Racing Driver', 'country' => 'Scotland', 'image' => null, 'bio' => 'A lifelong motorsport fan with 15 years in sim racing, at his best around Spa, Bathurst, Le Mans and the Nordschleife.'],
]);

$articles = fn () => collect([
    ['slug' => 'sim-racing-on-a-budget', 'date' => '28 February 2026', 'title' => 'Sim Racing on a Budget: How to Build a Pro-Level Rig Without the Pro-Level Debt', 'excerpt' => 'Ready to trade your controller for a steering wheel? Build a capable rig without emptying your bank account.', 'body' => 'A competitive setup starts with the fundamentals: a dependable force-feedback wheel, stable pedals and a seating position you can repeat every lap. Buy the parts that affect consistency first, then upgrade screens, cosmetics and accessories over time.'],
    ['slug' => 'esports-racing', 'date' => '28 February 2026', 'title' => 'Esports Racing: More Than Just “Playing Games” in Your Pants', 'excerpt' => 'Sim racing asks for the same focus, preparation and teamwork found throughout competitive motorsport.', 'body' => 'At team level, esports racing means preparation, telemetry, strategy and trust. Drivers practise together, study data and learn how to deliver under pressure—skills that make every race more rewarding.'],
]);

Route::get('/', fn (InstagramFeed $instagram) => view('site', ['page' => 'home', 'drivers' => $drivers(), 'articles' => $articles(), 'instagramPosts' => $instagram->posts()]))->name('home');
Route::get('/join', fn () => view('site', ['page' => 'join']))->name('join');
Route::post('/join', [EnquiryController::class, 'driver'])->middleware('throttle:5,10')->name('join.submit');
Route::post('/discord/interactions', DiscordInteractionController::class)->middleware('throttle:600,1')->name('discord.interactions');
Route::get('/auth/discord', [DiscordAuthController::class, 'redirect'])->middleware('throttle:20,1')->name('discord.login');
Route::get('/auth/discord/callback', [DiscordAuthController::class, 'callback'])->middleware('throttle:20,1')->name('discord.callback');
Route::post('/auth/discord/logout', [DiscordAuthController::class, 'logout'])->name('discord.logout');
Route::get('/team/sign-in', fn (TeamAccess $access) => $access->isConfigured() ? view('team.sign-in') : abort(404))->name('team.sign-in');
Route::middleware('team:member')->prefix('team')->name('team.')->controller(TeamEventController::class)->group(function () {
    Route::get('/events', 'index')->name('events');
    Route::get('/events/{event}', 'show')->name('events.show');
    Route::post('/events/{event}', 'respond')->middleware('throttle:20,1')->name('events.respond');
    Route::post('/events/{event}/place', 'answerPlace')->middleware('throttle:20,1')->name('events.place');
});
Route::middleware(['team:manager', 'throttle:60,1'])->prefix('team/manage')->name('team.manage.')->controller(ParticipationController::class)->group(function () {
    Route::get('/participation', 'index')->name('participation');
    Route::get('/participation/export', 'export')->name('participation.export');
    Route::put('/{event}/attendance', 'attendance')->name('attendance');
});
// Before the event routes, which would read "simulators" as an event.
Route::middleware(['team:manager', 'throttle:60,1'])->prefix('team/manage/simulators')->name('team.manage.simulators')->controller(SimulatorController::class)->group(function () {
    Route::get('/', 'index');
    Route::put('/', 'save')->name('.save');
    Route::post('/command', 'updateCommand')->name('.command');
});
Route::middleware('team:manager')->prefix('team/manage')->name('team.manage.')->controller(ManageRaceEventController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
    Route::get('/{event}', 'show')->name('show');
    Route::get('/{event}/edit', 'edit')->name('edit');
    Route::put('/{event}', 'update')->middleware('throttle:20,1')->name('update');
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/{event}/publish', 'publish')->name('publish');
        Route::post('/{event}/publish/posted', 'confirmPosted')->name('publish.posted');
        Route::post('/{event}/publish/not-posted', 'confirmNotPosted')->name('publish.not-posted');
        Route::post('/{event}/close', 'close')->name('close');
        Route::post('/{event}/cancel', 'cancel')->name('cancel');
        Route::post('/{event}/duplicate', 'duplicate')->name('duplicate');
        Route::post('/{event}/sync', 'sync')->name('sync');
        Route::post('/{event}/remind', 'remind')->name('remind');
    });
});
Route::middleware(['team:manager', 'throttle:60,1'])->prefix('team/manage/{event}')->name('team.manage.')->controller(ManageLineUpController::class)->group(function () {
    Route::post('/confirm', 'confirm')->name('confirm');
    Route::post('/entries', 'addEntry')->name('entries.store');
    Route::delete('/entries/{entry}', 'removeEntry')->whereNumber('entry')->name('entries.destroy');
    Route::get('/entries/{entry}/stint-plan', 'showStintPlan')->whereNumber('entry')->name('stint-plan');
    Route::post('/entries/{entry}/stint-plan', 'startStintPlan')->whereNumber('entry');
    Route::post('/entries/{entry}/channel', 'startChannel')->whereNumber('entry')->name('entries.channel');
    Route::put('/line-up', 'save')->name('line-up');
    Route::post('/thread', 'startThread')->name('thread');
});
Route::get('/results', [RaceResultController::class, 'index'])->name('results');
Route::post('/results', [RaceResultController::class, 'store'])->middleware('throttle:5,10')->name('results.submit');
Route::delete('/results/{raceResult}', [RaceResultController::class, 'destroy'])->middleware('throttle:20,1')->name('results.destroy');
Route::get('/results/{raceResult}/image', [RaceResultController::class, 'image'])->name('results.image');
Route::get('/partners', fn () => view('site', ['page' => 'partners']))->name('partners');
Route::view('/stint-planner', 'stint-planner')->name('stint-planner');
Route::post('/stint-planner/publish', [StintPlanController::class, 'publish'])->middleware('throttle:20,1')->name('stint-planner.publish');
Route::post('/stint-planner/discord', [StintPlanController::class, 'discord'])->middleware('throttle:5,1')->name('stint-planner.discord');
Route::post('/stint-planner/availability-sync', [StintPlanController::class, 'syncAvailability'])->middleware('throttle:20,1')->name('stint-planner.availability-sync');
Route::get('/stint-planner/excel-template', function () {
    $path = storage_path('app/private/downloads/Toga_Racing_Stint_Planner.xlsx');

    abort_unless(is_file($path), 404);

    return response()->download($path, 'Toga_Racing_Stint_Planner.xlsx');
})->name('stint-planner.template');
Route::get('/stint-overlay/{token}', [StintPlanController::class, 'overlay'])->name('stint-overlay');
Route::get('/stint-overlay/{token}/data', [StintPlanController::class, 'data'])->name('stint-overlay.data');
Route::get('/stint-availability/{token}', [StintPlanController::class, 'availability'])->name('stint-availability');
Route::post('/stint-availability/{token}', [StintPlanController::class, 'saveAvailability'])->middleware('throttle:20,1')->name('stint-availability.save');
Route::post('/partners', [EnquiryController::class, 'sponsor'])->middleware('throttle:5,10')->name('partners.submit');
Route::get('/enquiry-received/{type}', fn (string $type) => in_array($type, ['driver', 'sponsor', 'race-result'], true)
    ? view('site', ['page' => 'thanks', 'enquiryType' => $type])
    : abort(404))->name('enquiry.thanks');
Route::get('/gallery', [GalleryController::class, 'index'])->name('gallery');
Route::post('/gallery/images', [GalleryController::class, 'store'])
    ->middleware('throttle:10,10')
    ->name('gallery.store');
Route::delete('/gallery/{image}', [GalleryController::class, 'destroy'])
    ->where('image', '[A-Za-z0-9._-]+')
    ->middleware('throttle:20,1')
    ->name('gallery.destroy');
Route::get('/news', fn () => view('site', ['page' => 'news', 'drivers' => $drivers(), 'articles' => $articles()]))->name('news');
Route::get('/news/{slug}', function ($slug) use ($drivers, $articles) {
    return view('site', ['page' => 'article', 'article' => $articles()->firstWhere('slug', $slug) ?? abort(404), 'drivers' => $drivers(), 'articles' => $articles()]);
})->name('article');
