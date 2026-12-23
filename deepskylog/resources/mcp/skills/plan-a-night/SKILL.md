---
name: plan-a-night
description: Plan an observing night with DeepskyLog, from the weather and the best site to a list of objects with times. Use when the observer asks what to observe in a night, wants a plan, schedule or observing list for a night, or asks whether and where to go out and observe.
---

# Plan an observing night

Make a plan the observer can take to the telescope: where and when to observe, which objects, and in which order. All tools are DeepskyLog's.

## 1. Settle the question

Take what the observer already said: the night, site, telescope, hours, and what they like to see. Call `get-my-profile` for the ids of their sites and instruments.

Fill in the rest yourself: tonight, their standard telescope, the whole dark part of the night, 10 minutes per object. Say which defaults you used. Only ask first when the answer changes the plan completely, and then ask one question.

## 2. Choose the night and the site

- The observer named a site: `get-night-forecast` with its `location_id`.
- They did not, and have more than one site: `find-best-site`. It compares the sites within 250 km of their standard location; pass `radius_km` when they want to stay closer or travel. Use `for: planets` when they want planets or double stars.
- The night is beyond the forecast: skip the weather, and say that the plan does not know it yet.

When the forecast is bad, say so before anything else and name the better night or site, if there is one. Go on with the plan if the observer wants it anyway.

## 3. Choose the objects

Plan for the clear hours, not the whole night: the hours divided by the minutes per object is about how many objects fit. Choose some more, as not all of them will fit.

- **No special wishes, or wide-field objects for a small telescope or binoculars:** `get-tonights-best` with the night, `location_id` and, for another telescope than the standard one, `instrument_id`. For an instrument with a wide field it puts large objects first. It knows the Moon and the seeing, and adds planets, comets and lunar features.
- **A wish** (galaxies in Leo, the Herschel 400, close double stars): `find-objects` with `instrument_id`, `location_id`, `visible: difficult`, `seen: unseen` and `well_placed_month`. It assumes a dark sky, so with a bright Moon prefer clusters, planetary nebulae and double stars to galaxies and faint nebulae.
- **An observing list they have:** `list-my-observing-lists`, then plan that list in step 4.

Call `list-sky-events` with `from` the night's date and `until` the day after: an eclipse, occultation or shadow transit in the hours chosen goes in the plan at its own time. For a planet they ask about, `get-solar-system-object` has the best moment and what its moons do.

Mix easy and challenging objects, unless they asked for one kind.

## 4. Give the objects times

`plan-observing-list` needs a list, and making a list needs a token that may write.

**When `create-observing-list` is available:**

1. Show the night, the site and the objects, and ask whether to save them as a private list.
2. After a yes, call `create-observing-list`.
3. Call `plan-observing-list` with that list, the night, `location_id`, and the clear hours as `from` and `until`.
4. Show the schedule, and which objects did not fit and why. Change it if they want.
5. Save it with `save-observing-list-times` and the same arguments once they agree.

For a list they already have, start at 3. Saving replaces the times the list had: say so, and offer `as_new_list`.

**When it is not available:** give the objects in the order of their `best_time`, when `get-tonights-best` gave one. Say that a token with the "write" permission lets you save the plan.

## 5. Hand over the plan

Keep it short enough to read on a phone:

- the site, the night, the hours, and the weather in one line
- a table with the time, object, type, altitude, and how hard it is
- what matters for this night, when the forecast says so: when to put the telescope outside (`cool_down`), dew, the hours with the Moon, the seeing
- the links `url` and `at_the_eyepiece` of a saved list

## Keep it honest

- Give only values the tools gave: no magnitudes, times or forecasts from memory.
- `contrast_reserve` says how hard an object is. Below 0.1 is questionable: don't present it as a sure thing.
- A forecast is a forecast. For a night more than two days ahead, advise to check it again.
- Times are local at the site; a night is named after its evening.
