# Using DeepskyLog with Claude (MCP)

DeepskyLog has an MCP server at `https://test.deepskylog.org/mcp`. When you
connect an AI assistant such as Claude to it, you can ask about your logbook,
your equipment and the coming nights in ordinary language. Claude reads the
answers from DeepskyLog itself, so they are your data and DeepskyLog's
calculations, not guesses.

The server runs on `test.deepskylog.org` for now. The address changes when the
new DeepskyLog moves to `www.deepskylog.org`.

Claude acts as you, with the rights of a personal access token you make
yourself. It sees your own observations, equipment, locations, lists and
goals, and everything DeepskyLog shows publicly. It never sees other
observers' private data, and it cannot change or delete anything. The
exceptions are logging a new observation, changing one of your own
observations, writing and changing your sessions, adding and changing your
locations, creating an observing list and changing one of your own lists
(its name, description, publicity, objects and times), and only with a token that has the
`write` permission. Administrators and database experts can also add objects.

## 1. Make an access token

1. Log in to DeepskyLog and open **API tokens** in the user menu
   (`/user/api-tokens`).
2. Give the token a name, for instance `Claude`.
3. Leave **read** ticked. Also tick **write** if Claude may log and change
   observations, add locations, create observing lists and change your lists
   for you.
4. Copy the token right away. DeepskyLog shows it only once.

Treat the token like a password. If it leaks, delete it on the same page and
make a new one.

## 2. Connect Claude

### Claude Code (terminal, VS Code, JetBrains)

```bash
claude mcp add --transport http --scope user deepskylog \
  https://test.deepskylog.org/mcp \
  --header "Authorization: Bearer YOUR_TOKEN"
```

`--scope user` makes DeepskyLog available in every project. Leave it out to
add it to the current project only. Check the connection with `/mcp` inside
Claude Code: `deepskylog` should be listed as connected, with 26 tools, or 35
with a write token.

### Claude Desktop

Claude Desktop's own connectors need OAuth, which DeepskyLog does not offer
yet. Connect through the small `mcp-remote` bridge instead, which needs
Node.js. Add the `mcpServers` part below to `claude_desktop_config.json`,
next to whatever the file already holds. You can open the file in two ways:

- In Claude Desktop, choose **Settings → Developer → Edit config**. The
  Developer section only appears after you turn on developer mode in the
  app menu (☰ at the top left): **Help → Enable Developer Mode**.
- Or open the file directly in a text editor:
  - Linux: `~/.config/Claude/claude_desktop_config.json`
  - macOS: `~/Library/Application Support/Claude/claude_desktop_config.json`
  - Windows: `%APPDATA%\Claude\claude_desktop_config.json`

In an organization account (Team or Enterprise), the administrators can turn
off local MCP servers. If DeepskyLog doesn't appear after a restart, ask them.

```json
{
  "mcpServers": {
    "deepskylog": {
      "command": "npx",
      "args": [
        "-y", "mcp-remote",
        "https://test.deepskylog.org/mcp",
        "--header", "Authorization: Bearer ${DEEPSKYLOG_TOKEN}"
      ],
      "env": { "DEEPSKYLOG_TOKEN": "YOUR_TOKEN" }
    }
  }
}
```

Restart Claude Desktop. DeepskyLog then appears under the tools icon of the
chat box.

### claude.ai (web) and the mobile apps

These need OAuth, which DeepskyLog does not offer yet, so they can't connect
for now.

### When DeepskyLog has new tools

Claude reads the list of tools when it connects, and keeps the old list until
it connects again. If Claude says it can't do something this guide describes,
or you count fewer tools than the 26 (37 with a write token, 40 for
administrators and database experts) above, reconnect and start a new
conversation:

- **Claude Desktop:** quit it completely and start it again. Closing the
  window may leave it running in the background, so use **Quit** in its menu
  or tray icon.
- **Claude Code:** type `/mcp`, choose `deepskylog` and reconnect.

If you then have only the 26 tools that read, your token may not write: make
a new one with the "write" permission (step 1).

## 3. What you can ask

You don't need to name the tools. Just ask, and Claude picks the tools and
combines them. The examples below are grouped by what they use. The tool
names in brackets are only for reference.

### Your equipment and sites

- "Which telescopes and eyepieces do I have in DeepskyLog, and which one is my
  standard telescope?" *(get-my-profile)*
- "What magnifications do I get with my 10-inch and my eyepieces?"
- "What is in my travel kit, and which magnifications and fields does it
  give?" *(list-my-instrument-sets: your instrument sets, and for one set
  the magnification, exit pupil and true field of each telescope with each
  eyepiece and lens of it)*
- "Which of my locations has the darkest sky?"

Claude usually starts with your profile. The other questions use your
standard telescope and location. For a single object you can name another
instrument ("with my binoculars"), and for Tonight's best and the forecast
another of your locations ("from the Ardennes site"). Tonight's best also
works for any of your telescopes and binoculars.

### Objects

- "Find the Veil Nebula in DeepskyLog." *(search-objects)*
- "Make an observing list of the objects in this PDF." Claude reads the names
  from the file and saves them in one go; it tells you which ones DeepskyLog
  does not know. *(create-observing-list)*
- "Tell me about NGC 7331. Can I see it with my telescope from home, and at
  what magnification?" *(get-object: the contrast reserve and the best
  magnification)*
- "Which galaxies in Leo that I haven't seen does my 12-inch show?"
  *(find-objects: by type, constellation, catalog or list, magnitude, size,
  separation, seen or drawn, month and how well your telescope shows them)*
- "Which double stars between 2 and 5 arcseconds can my 4-inch split?"
- "Large nebulae over half a degree that are well placed in August."
- "Can my 8-inch split STF 2382?" *(get-object: for a double star, whether
  your telescope splits it)*
- "Does my O-III filter help on the Veil?" *(get-object: for an emission
  nebula, how much each of your nebula filters gains)*
- "How do I find M 97? Any tips from other observers?" *(get-object: the
  finding notes on the object page)*
- "How did other observers describe NGC 7331 with a 10-inch?"
  *(list-object-observations: their public observations, with the
  description, aperture, magnification and sky; Claude names the observers
  and links to their pages)*
- "Compare my last description of M 51 with those of others. What did I
  miss?"
- "Did anyone see the central star of M 57, and with what aperture?"
- "In which months can I see NGC 7331 best from home?"
- "What does Dreyer's description of NGC 891 mean in plain words?"
- "Observers who saw Stephan's Quintet, what else did they see?"

Names can be written in any common spelling: `M31`, `M 31`, `Andromeda
Galaxy`, `Sigma 2816`, `NGC891`.

### Tonight and the coming nights

- "What should I observe tonight?" *(get-tonights-best)*
- "And with my 10x50 binoculars from the Ardennes site?" (for a wide field,
  large objects come first)
- "Give me 15 objects for the second half of the night, only ones I haven't
  seen, from the Messier and Caldwell catalogs."
- "Will it be clear this week at my standard location? When should I put my
  Dobsonian outside to cool down?" *(get-night-forecast: clouds, Moon, seeing,
  dew and cool-down time)*
- "Show me the forecast hour by hour for Saturday night."
- "Which of my sites is best tonight, and which night is best this week?"
  *(find-best-site: clouds, Moon and the darkness of each of your sites; for
  planets the seeing. Only sites within 250 km of your standard location,
  unless you give another distance)*
- "Which night this week is best for planets?" (uses the seeing forecast)

### What to observe next, and new equipment

- "What should I look at next, based on what I have seen so far?"
  *(get-next-for-you: unseen objects that observers who saw the same objects
  saw too, and that your standard telescope shows)*
- "Which of those are well placed in February?"
- "What is the object of the month, and can I see it from home?"
  *(get-object-of-the-month: the objects of the month of Astroforum, how many
  observed them and whether you did)*
- "Which objects did I only see with my old 80 mm that are worth another look
  with the 12-inch?" *(get-objects-to-revisit)*
- "Which objects would look much better now that I never drew?"
- "What would a 16-inch f/4.5 show me that my 10-inch doesn't?"
  *(get-equipment-gain: how many objects become visible, of which types, and
  the most observed ones you haven't seen)*
- "Compare 10x50 and 20x80 binoculars for my dark site."
- "Would a 6 mm 100° eyepiece add anything to my Dobsonian?"
- "Which eyepiece am I missing for my 10-inch?" *(get-eyepiece-gaps: the
  magnifications your eyepieces give, the gaps between them and the focal
  lengths that fill them)*
- "And with only the eyepieces of my travel kit?"

DeepskyLog calculates these the first time you ask, which takes a few seconds
to a minute; Claude asks again by itself. You can start 30 new calculations an
hour. The numbers for equipment only count objects that become visible: a
larger telescope also shows more detail in what you already see. With a write
token Claude can make an observing list of any of the results.

### Planning a trip

- "What could I see from La Palma in the first week of May with my 10-inch that
  I can't see at home?" *(plan-trip)*
- "Only globular clusters and nebulae, and only what never rises high enough at
  home."
- "Which night of that week has the least Moon?"
- "Make a list with times for each night." *(create-trip-lists, write token
  only)*

The place does not have to be one of your locations, and a trip has at most 14
nights. The sky brightness comes from what observers measured nearby, else
Claude counts on a dark site (SQM 21.5): give the SQM if you know it. Check
that Claude has the right place: the answer links to the trip planner page,
which shows it on the map.

### The Moon, planets, comets and events

- "When can I see Jupiter tonight, and what do its moons do?"
  *(get-solar-system-object: when it is high enough in a dark enough sky at
  your site, how bright it is, and the transits, shadows and Great Red Spot)*
- "What is there to see on the Moon on Friday?" (the phase and the features at
  the terminator)
- "Which nights this month is the light good for Copernicus?"
- "Which side of Mars do I see at midnight, and when is its next opposition?"
- "How bright is comet C/2017 K2 now, and is it well placed?"
- "What happens in the sky this month?" *(list-sky-events: conjunctions,
  occultations, eclipses, meteor showers, shadows on Jupiter and more, with
  the times at your site)*
- "When is the next solar eclipse I can see from home?"

Eclipses are known three years ahead, the other events about 45 days. Events
you cannot see from your site are left out unless you ask for them.

### Your logbook

- "What did I observe last month?" *(list-my-observations)*
- "Show me all my observations of M 51 with the full descriptions."
  *(get-observation for the full text)*
- "Which objects did I look for but not see in 2025?"
- "List the observations I made a drawing of this year."
- "How many different deep-sky objects have I seen, and in which
  constellations did I observe most?" *(get-my-statistics)*
- "Compare my observing year 2025 with 2024."
- "Show my sessions of last summer." *(list-my-sessions)*
- "Which objects did I observe in my last session?"

### Catalogs, lists and goals

- "How far am I with the Herschel 400? Which ones do I still need?"
  *(get-catalog-progress)*
- "Which Messier objects have I seen but never drawn?"
- "Show my observing lists." *(list-my-observing-lists)*
- "Only show my public lists which don't have a description."
  *(list-my-observing-lists, with own_only, public and has_description)*
- "Which objects on my list 'Autumn galaxies' haven't I seen yet?"
  *(get-observing-list)*
- "How are my observing goals going? Will I make the Arp goal before the end
  of the year?" *(list-my-goals)*
- "How many lunar features do I still have to draw for my goal?"
  *(list-my-goals)*

### Planning a list for a night

- "Plan my list 'Autumn galaxies' for Saturday from the Ardennes site,
  between 22:00 and 02:00, 15 minutes per object." *(plan-observing-list)*
- "Which objects of that list don't fit in the night, and why?"
- "Plan it again, but leave out what I have already seen."

Claude shows the time and altitude of each object, in the order to observe
them. With a write token it can save the schedule in your list, or as a new
list *(save-observing-list-times)*. This also works for a public list of
another observer, saved as a list of your own. A list with times opens as a
plan at the eyepiece. Saving replaces the times the list had.

### Creating an observing list (write token only)

- "Make tonight's best into an observing list called 'Friday night'."
- "Plan next Tuesday with my small refractor: wide-field objects and the
  object of the month. Save it as a list with a time for each object."
- "Put the first 20 Herschel 400 objects I still need into a private list."
- "Create a list with M 81, M 82, NGC 3077 and NGC 2976, in that order."

Claude asks before it creates a list. A new list is private unless you ask
for a public one. Names DeepskyLog does not know are reported and left out.
The answer has the link to the new list, where you can plan its times, take
it to the eyepiece or export it.

### Changing a list (write token only)

- "Write a short description for each of my public lists that has none."
- "Change the description of 'Ultra Thin Galaxies' to: Edge-on galaxies
  thinner than 1:10, best in a 12-inch or larger."
- "Make my list 'Friday night' public."
- "Rename my list 'Friday night' to 'Autumn galaxies'."
- "Make all my public lists with fewer than five objects private."
- "Add NGC 7331 and Stephan's Quintet to 'Autumn galaxies', and remove M 74."
  *(edit-observing-list-objects)*
- "Note with M 33 in that list: try the UHC filter on NGC 604."
- "Move M 42 in tonight's list to 23:30."
- "Remove all times from that list." *(save-observing-list-times)*

Claude shows you what will change and asks before it changes a list
*(update-observing-list)*. Only your own lists can be changed, and the objects
of lists a club of yours edits together; an empty description removes it. A new name may not be that of another of your lists;
the link to the list stays the same. Making a public list private ends the subscriptions
of other observers to it.

### Adding objects (administrators and database experts, write token only)

- "Some objects of this PDF are not in DeepskyLog. Look them up in SIMBAD,
  show me what you find and add them." *(add-objects)*

Everybody sees a new object, so only administrators and database experts have
this tool, and it only works in that role: choose it in the user menu, and
go back to observer to make an observing list. Claude first checks the objects without adding
anything: which are new, which DeepskyLog has under another name, which may
be duplicates and what lies nearby. Compare the positions with the source
before you agree. New objects wait on the object reviews page
(`/admin/object-reviews`), with their source, until someone checks them.
Existing objects can get an extra name, but their data is not changed.

- "Add the names of this table to the objects DeepskyLog already has."
  *(add-names-and-parts)*
- "Look up in SIMBAD which nebulae belong to the Orion B cloud, and record
  them as parts of LDN 1630."

This adds alternative names, and which object is part of which. Claude checks
first here too: a name that another object already has is refused, and you see
how far apart the linked objects are. It only adds: to remove a name or a
link, use the edit page of the object.

- "The size of LDN 1773 looks wrong. Compare it with Lynds's catalogue and
  correct it." *(correct-object)*
- "Check the type and position of NGC 6455 and NGC 6526 in SIMBAD."

This corrects the type, position, magnitude, size and position angle of an
object, or makes a wrong value unknown. Claude first shows the old and new
values, and changes them only after you agree. The old values and the source
are kept in the review note on the edit page of the object, so you can put them
back.

### Logging an observation (write token only)

- "Log M 51 for last night at 23:40: easily seen with direct vision at 150x,
  two cores, a hint of the spiral arm. Seeing was good."
- "I saw Jupiter at 01:15 this morning with my 4-inch refractor and the 9 mm
  eyepiece. Log it: the GRS was on the central meridian."
- "Log M 101 for 12 March from the Ardennes site: not seen, sky too bright."
- "Log Epsilon Lyrae at 22:30 at 250x: both pairs split, all four stars
  white."
- "I saw two sun dogs and a Parry arc this morning at 09:30. Log them."

Claude writes down your own words, shows you what it will save and asks
before it logs the observation *(create-observation)*. Give the night as the
evening date and the local time at the location: a time before noon is the
morning after that evening. The Sun has the day itself, and for anything else
seen by day ("Venus on 3 May at 10:00") Claude can give the calendar date
instead. Without a location or telescope, your standard ones are used; name an eyepiece, lens or filter to add it. For a deep-sky
object Claude can also save the visibility (from "very simple, prominent
object" to "definitely not seen") and whether it looked stellar, extended,
resolved or mottled. A double star has the scale of the observation form
instead: resolved, appears as an 8, or not resolved, with whether both stars
looked equally bright and the colour of each (white, red, orange, yellow,
green, blue). For any observation Claude saves the magnification, seeing,
transparency, SQM, limiting magnitude and your class (A, B or C). An observation of
the Sun, the Moon, a planet or a planet's moon can also get the event it is of:
a solar or lunar eclipse, a transit of Mercury or Venus, an occultation, or a
transit or shadow of a moon of Jupiter or Saturn. Of the Sun Claude also saves
the sunspot groups and sunspots you counted (the Wolf number follows from them),
or the Wolf, Beck, CV, SN or IS number you give. An atmospheric phenomenon
(a halo, sun dog, rainbow, aurora, noctilucent clouds, ...) is saved without a
telescope unless you name one, and without seeing, transparency and SQM; one
seen from 06:00 on has the day itself as its date.

- "Here are my notes of last night, 14 objects. Log them all."

Claude logs up to 50 observations at once *(create-observations)*. DeepskyLog
checks each one, and says which were refused and why; the others are saved.

**A whole logbook or spreadsheet?** Don't let Claude log hundreds of
observations one by one: it has to write out each of them, which uses a lot of
your Claude usage. Ask for a CSV file instead, and import that yourself on the
[import page](https://test.deepskylog.org/observation/import):

- "Write a script that turns this spreadsheet into a CSV file for DeepskyLog's
  import page. Use the names of my locations and telescopes in DeepskyLog, and
  show me the first five lines."

Import a few lines first and look at them on the site, then the rest.

DeepskyLog checks the observation as the observation form does: an object
below the horizon of the location at that moment is refused until you
confirm the night, time and location are right, and an observation of the
same object at the same moment with the same telescope is reported instead
of saved twice. Add a drawing on the site: the answer has the link to the
observation.

DeepskyLog is for visual observations: what you saw with your own eyes, and
your sketches and drawings. Claude is told not to log objects you only
photographed or saw on a camera's screen. Photographs are welcome on
[AstroBin](https://www.astrobin.com/).

### Changing an observation (write token only)

- "In my observation of M 51 of last night, the time was 23:10, not 23:40."
- "Add to my observation of NGC 891: the dust lane was visible with averted
  vision at 200x."
- "Change the visibility of my last M 101 observation to not seen, and
  remove the filter."
- "My observations of 14 March were made from the Ardennes site, not from
  home. Change the location of all of them."

Claude shows you what will change and asks before it changes an observation
*(update-observation)*. Only the fields you name change. A new time stays in
the same night, and a new location keeps the local time. Claude can replace
the description with your new text, which loses its bold, lists and other
formatting, or add a paragraph at its end. The object can only become
another object of the same kind; for another kind, delete the observation on
the site and log it again. The horizon check and the check for a second
observation of the same object, moment and telescope apply here too. Only
your own observations can be changed, and Claude can't delete them or
change their drawing.

### Sessions (write token only)

- "Make a session of last night: from home, 21:30 to 02:00. It was cold but
  very steady, and a fox came to look." *(create-session)*
- "Make one session of my week on La Palma, 1 to 7 May."
- "Add to that session that the dew stopped us at two." *(update-session)*

A session is the report of a night, or a few nights, at one location. Your
observations of those dates are in it by themselves, also those you log later.
Claude shows you the text and asks before it saves; the session is public at
once. Say nothing about the weather and the page shows the measured weather of
that night. Claude warns you when you already have a session that night. Add
other observers and a picture on the page of the session: DeepskyLog sends
those observers an invitation, so Claude can't do that.

### Locations (write token only)

- "Add a location Teide at 28.30° N, 16.51° W, SQM 21.6." *(create-location)*
- "Add my garden as a location, but hide it from others."
- "I measured 20.8 at home last night: change the SQM of that location."
  *(update-location)*
- "Make the Ardennes site my standard location."

Give the coordinates, or let Claude look them up and check them. DeepskyLog
looks up the elevation, country and time zone. The sky is an SQM value, a
limiting magnitude or a Bortle class; the others follow from it. Other
observers can see where a location is unless you hide it. Claude warns you
when you already have a location with that name or within a kilometre, and
before it moves a location with observations more than 5 km. Delete a
location, or draw its local horizon, on the site.

## 4. Questions that combine tools

Claude is most useful when it chains several tools together:

- "Which clear night this week is best, and what should I observe then from
  my darkest site?"
  Compares your sites, then uses Tonight's best for the chosen night and
  site.
- "Plan a galaxy night: H400 galaxies I haven't seen that my 12-inch shows
  well, in a list in observing order."
  Uses one search on catalog, telescope and seen, then creates the list.
- "Look at my observations of the last three sessions and suggest what to
  look at next, similar objects I haven't seen yet."
  Uses your observations and the objects that other observers who saw them
  also saw.
- "Write a short report of my observing year for my club newsletter."
  Uses your statistics and your best observations.

### Plan a whole night in one go

In Claude Code (2.1.331 or later, also in VS Code) DeepskyLog brings two skills
of its own. The first is `plan-a-night`: the steps from the forecast and the best site to
a list with times. Just ask "plan my observing night for Saturday", or type
`/deepskylog:plan-a-night`. With a read token you get the plan in the chat;
with a write token Claude can also save it as a list, after asking you.
Claude's other apps don't load this skill, but can use the same tools.

### Log the notes of a night

The second skill, `log-my-notes`, turns your notes into observations (write
token only). Paste them, or give a file, a photo of your logbook page or a voice recording, and
ask "log my notes of last night", or type `/deepskylog:log-my-notes`. Rough
notes are fine:

> Friday, home, 12-inch, SQM 21.1. 22:40 M 65 + M 66 one field, 31 mm, 66
> brighter. 23:15 NGC 3628 faint streak, averted. 0:20 M 101 nope

Claude makes one observation per object, matches your telescope and
eyepieces, and keeps your own words. It shows you all of them, with its
questions, before it saves anything, and it tells you what you had already
logged that night. Objects you only
photographed are left out. Add drawings on the site afterwards.

**Spoken notes.** Did you record your voice at the telescope? Give the
recording (`.mp4`, `.m4a`, `.wav`, `.mp3`): "log the observations in
~/night.mp4, I speak Dutch in it". Claude Code turns it into text on your own
computer with the free program Whisper: the recording itself stays there, and
Claude only reads the text. If you don't have Whisper, Claude offers to install it; the first
time it also downloads a speech model of 0.5 to 1.6 GB. The times of your
observations follow from when you say something in the recording.

A few habits make it work much better:

- Say the time when you start: "It is 22:35, Friday 10 April."
- Say the catalog and the number slowly: "Messier 65", "NGC, 36, 28".
- Name your telescope, eyepiece and filter when you change them.
- Let the recording run, or say the time again after every pause.

Numbers can be misheard, so check the table Claude shows you before you say
yes. In Claude's other apps, paste the text your phone makes of the
recording.

## 5. Good to know

- **Dates** are the evening of the night (`2026-11-21` is the night from
  Saturday to Sunday), for observations of the Sun the day itself. **Times**
  are local at the location.
- **Contrast reserve**: below −0.2 the object is not visible, −0.2 to 0.1 is
  questionable, 0.1 to 0.35 difficult, 0.35 to 0.5 quite difficult, 0.5 to 1
  easy, and above 1 very easy. Claude knows this scale and explains it.
- Answers contain links to the DeepskyLog pages. Ask Claude for the link when
  you want to read more or edit something.
- Apart from logging and changing observations and sessions, adding and
  changing locations, and creating and changing your observing lists (with a write token), Claude can't change your data.
  Only administrators and database experts can also let it add objects,
  add names and parts, and correct objects.
  Delete observations and locations, add drawings and change equipment on
  the site.
- There is a limit of 60 requests a minute and 600 an hour. A long question
  can use a dozen requests.
- To stop Claude's access, delete the token on `/user/api-tokens`.
