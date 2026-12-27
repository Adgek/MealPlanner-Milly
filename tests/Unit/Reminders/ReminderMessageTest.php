<?php

use App\Enums\ProjectDueReason;
use App\Kitchen\ProjectCard;
use App\Kitchen\StashLine;
use App\Reminders\AheadOfDinner;
use App\Reminders\AheadTask;
use App\Reminders\ReminderMessage;
use App\Review\NightCard;
use App\Slack\PlanPostMessage;
use Carbon\CarbonImmutable;

/*
 * What each Slack reminder says (MM-13), with no database behind it (AGENTS.md).
 *
 * The parts are the ones the pages already use, so Slack says what the tablet and
 * /plan say: a night is NightCardBuilder's card (the cook's own name, the time the
 * picker allowed, the kid off-ramp, the planner's note and the household's reason
 * as two things, MM-20); a prep step or a thaw is AheadOfDinner's DueAhead, in the
 * dashboard's words; a project is ProjectCard's; the stash is StashLine's.
 */

const REMINDER_LINK = 'http://192.168.1.50:8000/plan';

function tonightsCard(array $changes = []): NightCard
{
    return new NightCard(...array_merge([
        'id' => 1,
        'date' => 'Tue 13 Jan',
        'cook' => 'Adrian',
        'timeAvailable' => '60-min+ project',
        'dinner' => 'Chili',
        'explanation' => null,
        'kidOffRamp' => 'Keep a bowl back before the chili powder.',
        'overrideNote' => null,
    ], $changes));
}

function aBlockProject(string $name, ProjectDueReason $reason = ProjectDueReason::NeverDone, array $changes = []): ProjectCard
{
    return new ProjectCard(...array_merge([
        'id' => 1,
        'name' => $name,
        'prepDate' => aDate('2026-01-12'),
        'reason' => $reason,
    ], $changes));
}

it('says tonight’s dinner, who is cooking, how long they have and the kid off-ramp', function () {
    expect(ReminderMessage::dinner(aDate('2026-01-13'), tonightsCard(), REMINDER_LINK))->toBe(
        "Tonight, Tue 13 Jan: Chili\n"
        ."Cooking: Adrian · 60-min+ project\n"
        .'Kids: Keep a bowl back before the chili powder.'
    );
});

it('carries the planner’s note, the raw split, and the household’s own reason as two things', function () {
    $card = tonightsCard([
        'cook' => 'Milly',
        'timeAvailable' => '15-min chaos (capped from 60-min+ project)',
        'dinner' => 'Beef Bulgogi',
        'kidOffRamp' => null,
        'explanation' => 'Ground beef: use half, put the rest back raw for White Boy Tacos on Wed 14 Jan.',
        'overrideNote' => 'Adrian is away',
    ]);

    expect(ReminderMessage::dinner(aDate('2026-01-13'), $card, REMINDER_LINK))->toBe(
        "Tonight, Tue 13 Jan: Beef Bulgogi\n"
        ."Cooking: Milly · 15-min chaos (capped from 60-min+ project)\n"
        ."Ground beef: use half, put the rest back raw for White Boy Tacos on Wed 14 Jan.\n"
        .'Just this date: Adrian is away'
    );
});

it('says a night off in one line, with the household’s reason and no cook', function () {
    $card = tonightsCard([
        'cook' => 'Nobody',
        'timeAvailable' => null,
        'dinner' => 'Nobody cooking — Out for dinner',
        'kidOffRamp' => null,
        'overrideNote' => 'Out for dinner',
        'isNightOff' => true,
    ]);

    expect(ReminderMessage::dinner(aDate('2026-01-13'), $card, REMINDER_LINK))
        ->toBe('Tonight, Tue 13 Jan: Nobody cooking — Out for dinner');
});

it('says when nothing fits, why, and where to fix it', function () {
    $card = tonightsCard([
        'dinner' => 'Nothing fits',
        'kidOffRamp' => null,
        'explanation' => 'Nothing in the vault is 60 minutes or less for Adrian.',
        'nothingFits' => true,
    ]);

    expect(ReminderMessage::dinner(aDate('2026-01-13'), $card, REMINDER_LINK))->toBe(
        "Tonight, Tue 13 Jan: Nothing fits\n"
        ."Cooking: Adrian · 60-min+ project\n"
        ."Nothing in the vault is 60 minutes or less for Adrian.\n"
        .'Add something that fits, or put a dinner on by hand: '.REMINDER_LINK."\n"
        .'(Opens on home wifi, not on mobile data.)'
    );
});

it('says when tonight is not planned at all, and where to plan it', function () {
    expect(ReminderMessage::dinner(aDate('2026-01-13'), null, REMINDER_LINK))->toBe(
        "Tonight, Tue 13 Jan: nothing is planned yet.\n"
        .'The plan: '.REMINDER_LINK."\n"
        .'(Opens on home wifi, not on mobile data.)'
    );
});

it('lists the prep to start, a soak and a thaw for tomorrow, in the dashboard’s words', function () {
    $rule = new AheadOfDinner('18:00', 'America/Toronto');
    $day = aDate('2026-01-13');

    $due = $rule->dueOn([
        AheadTask::prepStep(aDate('2026-01-14'), 'Chili', 'Soak the beans', 24),
        AheadTask::thaw(aDate('2026-01-14'), 'Frozen minestrone', 24),
        AheadTask::prepStep(aDate('2026-01-13'), 'Beef Bulgogi', 'Marinate the beef', 2),
    ], $day);

    expect(ReminderMessage::prep($day, $due, CarbonImmutable::parse('2026-01-13 08:00', 'America/Toronto')))->toBe(
        "Prep to start, Tue 13 Jan\n"
        ."• Marinate the beef — Start by 4:00 pm today · for Beef Bulgogi tonight\n"
        ."• Soak the beans — Start by 6:00 pm today · for Chili tomorrow\n"
        .'• Move Frozen minestrone from the freezer to the fridge — Start by 6:00 pm today · for dinner tomorrow'
    );
});

it('says “tomorrow” for a start after midnight, counted from the reminder’s own day', function () {
    $rule = new AheadOfDinner('18:00', 'America/Toronto');
    $day = aDate('2026-01-13');
    // A 12-hour soak for Wednesday's dinner starts at 6:00 am Wednesday, before
    // Wednesday's own prep reminder, so Tuesday's carries it.
    $due = $rule->dueOn([AheadTask::prepStep(aDate('2026-01-14'), 'Chili', 'Soak the beans', 12)], aDate('2026-01-14'));

    expect(ReminderMessage::prep($day, $due, CarbonImmutable::parse('2026-01-13 08:00', 'America/Toronto')))->toBe(
        "Prep to start, Tue 13 Jan\n"
        .'• Soak the beans — Start by 6:00 am tomorrow · for Chili tomorrow'
    );
});

it('has nothing to say on a day with nothing to start', function () {
    expect(ReminderMessage::prep(aDate('2026-01-13'), [], CarbonImmutable::parse('2026-01-13 08:00', 'America/Toronto')))->toBeNull();
});

it('says a start that has already gone by is overdue, from the reminder’s own day', function () {
    $rule = new AheadOfDinner('18:00', 'America/Toronto');
    $soak = AheadTask::prepStep(aDate('2026-01-14'), 'Chili', 'Soak the beans', 24);
    $early = AheadTask::prepStep(aDate('2026-01-14'), 'Chili', 'Soak the beans', 36);

    $items = [...$rule->dueOn([$early], aDate('2026-01-13')), ...$rule->dueOn([$soak], aDate('2026-01-13'))];

    // Sent at 8:00 pm on Tuesday, after both should have started.
    expect(ReminderMessage::prep(aDate('2026-01-13'), $items, CarbonImmutable::parse('2026-01-13 20:00', 'America/Toronto')))->toBe(
        "Prep to start, Tue 13 Jan\n"
        ."• Soak the beans — Overdue: it should have started by 6:00 am today · for Chili tomorrow\n"
        .'• Soak the beans — Overdue: it should have started by 6:00 pm today · for Chili tomorrow'
    );

    // Sent on Wednesday morning, after a missed day: the day words count from Wednesday.
    $late = $rule->dueOn([AheadTask::prepStep(aDate('2026-01-14'), 'Chili', 'Soak the beans', 24)], aDate('2026-01-13'));

    expect(ReminderMessage::prep(aDate('2026-01-14'), $late, CarbonImmutable::parse('2026-01-14 08:00', 'America/Toronto')))
        ->toBe("Prep to start, Wed 14 Jan\n".'• Soak the beans — Overdue: it should have started by 6:00 pm yesterday · for Chili tonight');
});

it('says the shop, the nights it buys for and the projects its list carries', function () {
    $text = ReminderMessage::shop(
        CarbonImmutable::parse('2026-01-11 10:00', 'America/Toronto'),
        [aDate('2026-01-12'), aDate('2026-01-13'), aDate('2026-01-14')],
        [aBlockProject('Big batch minestrone'), aBlockProject('Hummus', ProjectDueReason::Due)],
        REMINDER_LINK,
        CarbonImmutable::parse('2026-01-11 10:00', 'America/Toronto'),
    );

    expect($text)->toBe(
        "Shopping now, 10:00 am: the list for Mon 12 Jan to Wed 14 Jan, 3 nights\n"
        ."It also buys for the prep block on Mon 12 Jan: Big batch minestrone, Hummus\n"
        .'The list and its ticks: '.REMINDER_LINK."\n"
        .'(Opens on home wifi, not on mobile data.)'
    );
});

it('names the nights a plan holds, gaps and all, and leaves the projects out when there are none', function () {
    $text = ReminderMessage::shop(
        CarbonImmutable::parse('2026-01-14 17:30', 'America/Toronto'),
        [aDate('2026-01-15'), aDate('2026-01-18')],
        [],
        REMINDER_LINK,
        CarbonImmutable::parse('2026-01-14 17:31', 'America/Toronto'),
    );

    expect($text)->toStartWith("Shopping now, 5:30 pm: the list for Thu 15 Jan and Sun 18 Jan, 2 nights\nThe list and its ticks:");
});

it('says when the shopping reminder is late, rather than “now” hours after the shop', function () {
    $shopAt = CarbonImmutable::parse('2026-01-11 10:00', 'America/Toronto');
    $nights = [aDate('2026-01-12')];

    expect(ReminderMessage::shop($shopAt, $nights, [], REMINDER_LINK, $shopAt->addMinutes(ReminderMessage::ON_TIME_MINUTES - 1)))
        ->toStartWith('Shopping now, 10:00 am: the list for Mon 12 Jan, 1 night')
        ->and(ReminderMessage::shop($shopAt, $nights, [], REMINDER_LINK, $shopAt->addMinutes(ReminderMessage::ON_TIME_MINUTES)))
        ->toStartWith('Shopping today, 10:00 am — this reminder is late: the list for Mon 12 Jan, 1 night')
        ->and(ReminderMessage::shop($shopAt, null, [], REMINDER_LINK, $shopAt->addHours(12)))
        ->toStartWith("Shopping today, 10:00 am — this reminder is late\nThere is no plan");
});

it('cuts a reminder down to its first line and the way to the plan, for Slack’s too-long refusal', function () {
    expect(ReminderMessage::short("Prep to start, Tue 13 Jan\n• Soak the beans", REMINDER_LINK))->toBe(
        "Prep to start, Tue 13 Jan\n\n"
        .'The rest of this post did not fit in one Slack message. Everything is on the plan: '.REMINDER_LINK."\n"
        .'(Opens on home wifi, not on mobile data.)'
    );
});

it('says a shop with no plan has no list, and where to make one', function () {
    expect(ReminderMessage::shop(CarbonImmutable::parse('2026-01-11 10:00', 'America/Toronto'), null, [], REMINDER_LINK, CarbonImmutable::parse('2026-01-11 10:00', 'America/Toronto')))->toBe(
        "Shopping now, 10:00 am\n"
        .'There is no plan for this shop yet, so there is no list. Make one on the plan: '.REMINDER_LINK."\n"
        .'(Opens on home wifi, not on mobile data.)'
    );
});

it('says what is on the prep block, why, and what it makes, with a low stash under it', function () {
    $text = ReminderMessage::prepBlock(
        CarbonImmutable::parse('2026-01-12 20:00', 'America/Toronto'),
        CarbonImmutable::parse('2026-01-12 21:00', 'America/Toronto'),
        [
            aBlockProject('Big batch minestrone', ProjectDueReason::StashLow, ['freezerItem' => 'Frozen minestrone', 'makes' => 6]),
            aBlockProject('Hummus', ProjectDueReason::Due, ['dueOn' => aDate('2026-01-09')]),
        ],
        null,
        [
            new StashLine('Frozen lasagne', 0, true),
            new StashLine('Frozen minestrone', 1, true, ['Big batch minestrone']),
            new StashLine('Frozen chili', 1, true, ['Big batch chili']),
        ],
        REMINDER_LINK,
    );

    expect($text)->toBe(
        "Prep block now, 8:00–9:00 pm\n"
        ."On it:\n"
        ."• Big batch minestrone — On early: Frozen minestrone is running low. Makes 6 portions of Frozen minestrone\n"
        ."• Hummus — Due since Fri 9 Jan. Stocks the fridge\n"
        .'Mark each one done on the plan once it is made: '.REMINDER_LINK."\n"
        ."(Opens on home wifi, not on mobile data.)\n"
        ."Freezer stash running low:\n"
        ."• Frozen lasagne — none left. Running low, and no kitchen project makes it. Add one on the Kitchen page.\n"
        ."• Frozen minestrone — 1 portion. Big batch minestrone is on this block.\n"
        .'• Frozen chili — 1 portion. Running low: Big batch chili goes on the next prep block that is planned.'
    );
});

it('says a project already done early is done', function () {
    $text = ReminderMessage::prepBlock(
        CarbonImmutable::parse('2026-01-12 20:00', 'America/Toronto'),
        CarbonImmutable::parse('2026-01-12 21:00', 'America/Toronto'),
        [aBlockProject('Hummus', ProjectDueReason::Due, ['doneOn' => aDate('2026-01-11')])],
        null,
        [],
        REMINDER_LINK,
    );

    expect($text)->toContain('• Hummus — Done Sun 11 Jan. Stocks the fridge');
});

it('says an empty prep block is free, and why', function () {
    $start = CarbonImmutable::parse('2026-01-12 20:00', 'America/Toronto');
    $end = CarbonImmutable::parse('2026-01-12 21:00', 'America/Toronto');

    expect(ReminderMessage::prepBlock($start, $end, [], null, [], REMINDER_LINK))
        ->toBe("Prep block now, 8:00–9:00 pm\nNothing is on it: no kitchen project is due.")
        ->and(ReminderMessage::prepBlock($start, $end, [], aDate('2026-01-11'), [], REMINDER_LINK))
        ->toBe("Prep block now, 8:00–9:00 pm\nNothing is on it: the Sun 11 Jan shop that buys for it has no plan.");
});

it('says the link opens with Tailscale on when the plan is on the tailnet (decided after MM-10)', function () {
    $short = ReminderMessage::short("Tonight: Chili\nmore", 'http://100.70.28.100:8011/plan');
    $none = ReminderMessage::dinner(CarbonImmutable::parse('2026-01-12'), null, 'http://100.70.28.100:8011/plan');

    expect($short)->toEndWith(PlanPostMessage::TAILNET)
        ->and($none)->toEndWith(PlanPostMessage::TAILNET)
        ->and(ReminderMessage::short("Tonight: Chili\nmore", 'http://192.168.1.50:8000/plan'))
        ->toEndWith(PlanPostMessage::HOME_WIFI);
});
