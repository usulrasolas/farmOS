# Waterfowl

Adds quick forms that are laid out for a phone:

- **Flocks** adds flocks and goose pairs by name. The other forms need them.
- The dashboard has a link to each of these forms and pages, with the daily round on top.
- **Daily round** records a whole round of the flocks on one page: feed, eggs, an
  estimated bird count, and any problem.
- **Incubation** sets eggs, shows what is due, and records candling and hatches.
- **Birds** bands young, adds birds, and records deaths and sales.
- **Move** moves a flock or some birds to another place or flock.
- **Band check** shows which banded birds are present, missing or unexpected.
- **Medicine** records what birds were given, and which eggs and birds can't be
  sold yet.
- **Sales** records eggs, ducklings and adult stock that were sold or promised.
- **Purchases** records feed and supplies that were bought, and what they cost.

**Flock reports** adds up what was recorded, on one page.

It doesn't change any other farmOS module.

## Setting up

1. Enable the module (`drush en farm_waterfowl`).
2. Open **Quick forms > Flocks** (`/quick/flocks`) and enter a name for each flock,
   one on each line. Each is saved as a group asset. Every group that isn't
   archived shows on the forms.
3. To record eggs by breeding pair or trio, add those the same way and pick their
   flock under **Part of**. They then show under that flock. Eggs that can't be
   matched to a pair go in the flock's own boxes.
4. To record feed, open **Setup > Waterfowl settings**
   (`/farm/settings/waterfowl`) and add a feeding group for each set of flocks
   that eat together, with the unit you measure in. The same page has the list of
   feeds to pick from, and the currency and the weight. Set those two before the
   first sale or purchase, because they can't be changed after it.
5. Open **Quick forms > Move** (`/quick/move`), pick a flock, type the name of its
   pen and tick that it is its home. Do this for each flock that has one.
6. Open **Quick forms > Daily round** (`/quick/daily_round`).

Only managers see sales, purchases, prices and the Sales and Spending parts of the
reports. To let a worker see and enter them too, give that user the role **Sees sales
and spending**. For everybody else those logs and their numbers are left out of every
list and page. They can still say on the Birds form that a bird was sold, without a
price. The quantities are recognized by their labels (Price, Cost, Sold, Table eggs
sold, Hatching eggs sold, Feed bought, Bags and Items), so don't use these for other
logs that workers should see.

Managers can also change the waterfowl settings, and workers can't. Users, roles, modules
and the settings of the site itself are for administrators only.

The daily round needs permission to create harvest and observation logs, and to see assets,
logs and quantities. Feed boxes show only to users who may create input logs.
Incubation needs permission to create incubation logs, egg batches and animals, and to update egg batches. The farmOS Worker and Manager roles have it.

## What it saves

Every box is optional. A blank saves nothing. A typed zero is saved as zero.

The feed each group had last is already picked, so on most days only the amount
is typed. The feed can be changed for any round. "Second feed" is for a round
where a group gets two, such as pellets and scratch. A picked feed without an
amount saves nothing.

| Entry | Log | Status |
| --- | --- | --- |
| Feed | One input log per feeding group, naming every flock in it, with one quantity per feed | Done |
| Table, hatching and cracked eggs | One harvest log per flock, with one quantity per grade | Done |
| Birds, about | Observation log with an estimated count | Done |
| Problem | Observation log with the Priority flag | Pending, so it stays open until somebody closes it |

The bird count is only an estimate. It never adjusts inventory and never changes
a bird's own record.

A death with a band takes the bird off record, with the same log that the Birds form
makes. A number without its color counts only if exactly one bird in that flock has it,
because taking the wrong bird off record is worse than an open problem.

A death without a band comes off the flock's birds without bands, unless **No, only
report it** is picked. With N birds dead (1 if the number is blank), k found by their
band and u bands that weren't found, N − k − u have no band. If the flock has U birds
without bands on record, d = min(N − k − u, U) come off. The other N − k − d stay an
open problem. Record those on the Birds form when closing it. A flock whose number of
birds was never entered has U = 0, so there the report is all that is saved.

The cause of a death can be picked with one tap: predator, illness or injury. It is
saved with the log, also on the Birds form. If nothing is picked it isn't known.

### Photos

Under **Problem**, **Add a photo** opens the camera or the pictures on the phone. The
photo is saved on the log of that problem, together with everything else in the round.
A photo by itself is a problem of the kind Other.

The phone first draws the photo again, with 1280 pixels on the longer side at most, and
lowers the quality until it is 200,000 bytes or less. Only the pixels are drawn, so where
it was taken isn't in it. The server checks it, draws it once more, and keeps it as a
private file, which only users who may see the log can open.

It is sent as text in the entry itself, which takes 4 characters for 3 bytes. An entry is
kept twice on the phone while it waits, once to send and once to change, so a photo takes
up to 2 × 200,000 × 4 ÷ 3 ≈ 533,000 characters. Browsers keep about 5 million for a site,
so 9 photos fit while there is no connection. After that the form says so and
keeps the entry.

### Another day

**Yesterday**, or a date in the box beside it, saves the round for that day at noon.
The Save button then says which day it is for, and after saving the form is back at
today. A box that is left blank stays a gap for that day and is not a zero. A day more
than a year ago is refused, because it is usually a slip in the year.

What was typed on one day and not saved keeps that day. When the form is opened, saved or
corrected on a later day, it picks the day of typing and says so, and that can be changed.
The other forms have a date on each card, so they only say when it was typed.

### Questions before it saves

Save asks before two kinds of eggs go in. It only asks, and never refuses.

- **More than the birds can lay.** A bird lays about one egg a day at most. With B
  birds on record in the flock, and g days since its last egg entry, it asks when the
  eggs of that day add up to more than B × g. For 44 ducks that are entered daily the
  limit is 44. Without birds on record it doesn't ask.
- **Eggs that are in already.** If somebody else entered eggs of that flock for that
  day, it asks whether they are the same eggs or more. It also asks if you enter the
  same numbers twice yourself. **Same eggs, leave mine out** saves the rest of the
  round without them.

The server asks, so a round that was kept on the phone is asked about when it gets
there. Until then it stays on the phone.

### Blind head counts

The running average and the number on record show once a number is typed under
**Birds, about**. What somebody else counted today shows only as "a head count". With σ
the error of one count, the average of n counts is off by σ × √((1 + (n − 1)ρ) ÷ n),
where ρ says how much the counts depend on each other. Independent counts have ρ = 0,
and seeing the earlier result raises it.

### Parts of the round

**Eggs**, **Feed**, **Count** and **All** on top leave only those boxes. The phone
remembers the last one. A box with something in it stays visible, since it is saved too.
Enter goes to the next box. Only the Save button saves.

### If the server has a problem

An entry that the server can't handle is set aside on the phone, and the ones after it
go through. It is tried again every 30 seconds while the page is open.

### What was saved already

Each flock says what was saved today, or on the day that is picked. Tap an entry to
change its number or remove it. This needs a connection, because a change that is sent
later could undo what somebody else did. What is removed stays on record as abandoned
and counts nowhere. If a death is removed, its birds are back on record. The earlier
number stays in the revisions of the log.

The name of these logs has the number in it, such as "Eggs: Farm ducks, 24 table". If
the number is changed, here or on the page of the log, the name follows. A name that
somebody typed is left alone.

### What is on top

Eggs come first until noon, and feed after that. The order of the flocks is set under
**Setup > Waterfowl settings**, and flocks that aren't in it come last by name. A flock
with no birds on record and no entries for 14 days is folded to one line. That doesn't
happen while no flock has its number of birds entered.

Feed for flocks that eat together is known only as a total, so feed per dozen eggs
can be worked out for the feeding group and not for one flock in it. Feed logs
don't reduce a feed inventory.

If the feeds or the feeding groups change, a phone that still has the old page open can't
save its feed amount under the new settings. The user is asked to enter it again.

### To look after

Medicines that go on, and sick birds that a round reported, have a card on top:

- A medicine shows from the day after its first dose through its last dose. **Given
  now** saves a log that it was given. It never changes how long anything is on hold.
- A sick bird shows until it is **Better** or **Died**. **Treated** adds that to the
  report and keeps it open. A bird that died comes off record, as for any other death.

### Fewer eggs than usual

This compares the last 3 entries of a flock with the entries of the 14 days before
them. With m the average and s the standard deviation of those n entries, it reminds
if the average of the last 3 is

- below m − 2 × s × √(1/3 + 1/n), and
- at least 1 egg a day below m.

If nothing changed, chance alone gets there about once in 40 times. It needs 7
entries before, and the last 3 within 5 days. Today doesn't count, as it isn't over.

If a flock had eggs on 4 of the last 7 days and has no entry, the round asks about
yesterday until noon, and the dashboard about today after noon. If you don't know a
number any more, leave it blank. It then stays a gap and not a zero.

### What is left

Eggs start at a count, under **Count is really…** With C counted, and since then G
gathered, S sold, I set and U used, there are C + G − S − I − U. Cracked eggs are left
out. Count again when it is off.

Feed starts at the first purchase of it, or at a count. With S lb fed on the R days
that have an entry, out of E days since then, S × E ÷ R was fed. So a day that nobody
entered is taken to be like the others. What is left, divided by S ÷ R, is how many
days it lasts. At 5 days or less there is a reminder. It is as rough as the scale.

Those who may not see sales and purchases get the same number of eggs. For feed they
see the days, and not the pounds.

## Incubation

Open **Quick forms > Incubation** (`/quick/incubation`). There is a card for each
batch in the incubator, with the one that is due first on top, a card to set new
eggs, and a card for young that hatched under a parent. A batch is a number of
eggs of one breed, from one flock, set on one day. Batches set on different days
can share an incubator.

Every box is optional. A blank saves nothing, and a typed zero is saved as zero.

| Entry | What it saves |
| --- | --- |
| Set eggs | An egg batch asset with the flock as its parent, a done log with the number set, and pending logs for candling, the move to the hatcher and the hatch |
| Clear, Stopped growing | The candling log, marked done. Entered with the move, they are saved on that log |
| Moved to the hatcher | The move log, marked done |
| Hatched | The hatch log, marked done, and one animal asset with a head count for the young, with the batch as its parent. The batch is archived |
| They are in the brooder | On from the start. With a number hatched, a log that puts the young in the brooder. Switch it off if they stay in the incubator |
| Hatched, with More may still hatch | The same, but the batch stays open for another count, which adds to the same animal asset |
| Hatched under a parent | One animal asset with a head count, with the flock or pair as its parent if known, a hatch log, and a log that puts the young outside in that flock, or in the brooder |

Young that hatched under a parent have no egg batch, so they don't count in the
hatch rates. The banding reminder comes at the usual age. Being outside from the
start doesn't bring it forward.

A step that was skipped is marked as abandoned, so it doesn't stay on the list of
late tasks. The pending logs also show under Upcoming tasks on the dashboard. The
card follows the dates on those logs, so moving one there moves it here.

### Days for each breed

They are set at `/farm/settings/waterfowl`. The day the eggs are set is day 0, and
a due date is that day plus the number of days. Changes apply to eggs set from
then on. These are starting values, to replace with your own results:

| Breeds | Candle | To hatcher | Hatch | Source |
| --- | --- | --- | --- | --- |
| Ducks | 7 | 25 | 28 | [Cornell](https://www.vet.cornell.edu/animal-health-diagnostic-center/programs/avian-health/hatching-duck-eggs), for Pekins. [Metzer Farms](https://www.metzerfarms.com/hatching-instructions.html) gives about 28 days for most ducks and 28.5 for Runners |
| Geese | 7 | 27 | 30 | [FAO](https://www.fao.org/4/Y4359E/y4359e0a.htm), for all geese |

Neither source has a separate figure for call ducks or for Dewlap Toulouse. The
**Days** column of the hatch results shows how long each batch really took.

### Reminders of candling, lockdown and the hatch

They show on top of the daily round and on the dashboard. With C the date of the
candling, L the date of the move to the hatcher, H the hatch date and E the days in the **Early** column:

- Candling shows from C until it is recorded, or until lockdown is a day away.
- Lockdown shows from L − 1 until the move is recorded.
- If E = 0, the hatch shows from H − 1 as one fixed day.
- If E > 0, the hatch shows from H − E − 1 as a date to start watching from, which is
  H − E, with H as the usual day.
- The hatch stays until it is recorded without **More may still hatch**.
- Each batch has one line. Lockdown gives way to the hatch on H − E, and the line then
  says that the eggs weren't moved yet.

The one that started first is on top. Reminders beyond the first three are folded
away, on the daily round together with promises and bands.

For example, goose eggs set on March 1 have L = March 28, H = March 31 and E = 2, so
watching starts on March 29.

L and H are the dates of the pending logs. So moving a log moves its reminder, and
eggs that were set before this existed have the reminders too. Changing E also
applies to eggs that are already set.

| Breeds | Early | Watch from day | Source |
| --- | --- | --- | --- |
| Geese | 2 | 28 | [Michigan State University](https://www.canr.msu.edu/uploads/234/43487/livestock/raising_waterfowl.pdf): 28 to 30 days for most geese |
| Call ducks | 2 | 26 | [British Call Duck Club](http://www.britishcallduckclub.org.uk/Breedingcallducks.html): mark day 26 and day 28 |
| Other ducks | 0 | One fixed day, 28 | The sources above |

### Promising young before they hatch

On **Sales**, young can be promised from a batch that is still in the incubator. It
is always saved as a promise, for the hatch date if no other day is entered. Once
the hatch is entered, **Handed over** takes them off the young that hatched.

The batch's card says how many to expect. With n eggs left, and D of N eggs hatched
in finished batches of the same breed, or in all if the breed had fewer than 30:

- p = (D + 1) ÷ (N + 2)
- Expected = n × p
- Count on = n × p − 2 × √(n × p × (1 − p) × (1 + n ÷ N))

If the batch was candled, N leaves out the clear eggs. For example, 79 of 98 give
p = 0.8. Of 20 eggs, 16 are expected, and 16 − 2 × 1.96 = 12 can be counted on. This
example is one of the tests. The formula takes each egg as independent of the
others. A power cut hits all of them at once, so it isn't a guarantee.

More can be promised than can be counted on. The promises that are due last then
say so.

### Hatch rates

**Hatch results** (`/farm/waterfowl/hatches`) shows finished batches by breed, by
flock and one by one. With S eggs set, C clear and D hatched:

- Fertility = (S − C) ÷ S
- Hatch of fertile = D ÷ (S − C)
- Hatch of set = D ÷ S, which is fertility × hatch of fertile

For example, 300 set, 30 clear and 230 hatched give 90.0%, 85.2% and 76.7%, and
0.900 × 0.852 = 0.767. This example is one of the tests.

A total adds up the eggs first and then divides, so that each egg counts the same.
A batch that was never candled counts only towards hatch of set. The rates are
worked out from the logs each time, so correcting a log corrects the rates. They
rely on the quantity labels, so keep those when editing a log.

Farm ducks that share a pen are one flock, so their fertility is known for the
flock and not for a breed in it.

## Birds and bands

A banded bird is one animal asset with a leg band tag. Young without bands are one
animal asset with a head count, which a hatch makes. All other birds without bands
in a flock are one animal asset with a head count too, such as “Farm ducks without
bands”. It never asks to be banded. The band records are what the
farm goes by. A daily count or a band check never changes them.

Open **Quick forms > Birds** (`/quick/birds`):

| Entry | What it saves |
| --- | --- |
| Add banded birds | One animal asset per band, and one log that puts them in their flock |
| Already counted in that flock? | With Yes, the new bands also come off the birds without bands, so the flock has as many birds as before. With No, the flock gets bigger |
| Add birds without bands | A log that raises the head count of the flock |
| Bands you put on | The same, and takes that number off the head count of the young. The birds keep the hatch date and the parents of the young |
| Moved without bands | A log with the new place. If only some moved, they get their own head count |
| Died, or Sold without bands | A log that lowers the head count. For a sale it is a sale log |
| Died, Sold or Missing | A log that takes the birds out of their flock, and archives them. For a sale it is a sale log |

A band is a color and a number, and either can be missing. Red 5 and Blue 5 are two
birds. `Red 5`, `5 red` and `red5` are the same band, so the second one is refused.
Pick the color with one tap, or type it with the number when colors are mixed. The
colors used last come first, and a color that isn't there can be added on the spot.
The list is at `/farm/settings/waterfowl`. When looking up a bird, its number is
enough if no other bird has it.

Bands are typed with commas or new lines between them. `101 to 130` is a run of 30
bands, and `red 101 to 130` works too. At most 300 are taken at once. A dash is not
a run, because it can be part of a band number. If two kinds of birds have the same
color and number, put something in front, such as `goose red 5`.

### How many birds a flock has

Enter the number of birds of a flock on **Quick forms > Flocks** (`/quick/flocks`).
With T birds in all, B banded birds on record, Y young, and N in flocks inside it:

- Birds without bands that aren't young = T − B − Y − N

For example, 52 in all with 10 banded gives 42 without bands. A number that is less
than B + Y + N is refused, because then some of those birds are gone and the Birds
form has to say which. The number is what was there at that time, so it replaces
everything that was added or taken off before it.

### Reminders to band

With H the hatch date, the first reminder is on H + 9 weeks. Each “Not yet” moves
it to 7 days after that. When young move from the incubator or brooder to the
outside, the reminder is right away, at any age. It ends when none are left without
a band, or with “Not banding these”. Both numbers are set at
`/farm/settings/waterfowl`.

The reminder is one pending log for each group of young. It shows on top of the
daily round and under Upcoming tasks on the dashboard.

### Band check

Open **Quick forms > Band check** (`/quick/band_check`). With E the birds on record
in the flock, and S the birds seen:

- Present = E ∩ S
- Not seen = E − S
- Not on the list = S − E, such as a bird from another flock

If most were seen, tick that all were, or enter only the bands you didn't see. S is
then E without those.

Each bird that wasn't seen stays on record, and stays on the list, until someone
says what happened to it.

A flock has B banded birds and U birds without bands, so R = B + U. Banding k that
were counted gives (B + k) + (U − k), so R stays the same.

### Running average of head counts

A flock can be counted any number of times a day, by anyone. Every count is a log of
its own, with its time and the person who was logged in. The daily round and the
flock reports show their running average.

With R birds on record now, and n counts c that were made when r birds were on record:

- Average = R + Σ(c − r) ÷ n

A sale of 10 birds lowers R and not c − r, so older counts stay right. For example,
52 on record and counts of 50 and 51, then 10 are sold and the next count is 39. The
average is 42 + (−2 − 1 − 3) ÷ 3 = 40. This is one of the tests. Without any birds on
record it is the plain average of the counts.

It has the counts of the last 5 days, which can be changed at
`/farm/settings/waterfowl`, and at most the last 50. It starts over when the number
of birds is entered on the Flocks form. The lowest and highest count are shown with
it. Birds are missed more often than counted twice, and averaging doesn't take that
away, so the true number is often nearer to the highest.

### When a band check is suggested

The same counts are used, but only the ones after the last check. With M birds that
the check didn't find:

- d = average of (r − c) − M
- A check is suggested when |d| > 2σ ÷ √m, where m is n or 3, whichever is less

σ is how far a single count is usually off, which is 2 birds until you change it in
the settings. For example, 60 birds and counts of 58, 56 and 57 give d = 3, which
is more than 2 × 2 ÷ √3 = 2.3. A single count of 57 also gives 3, but its limit is
4. Both are tests. More counts than 3 don't make the limit smaller, because missed
birds would then suggest a check all the time.

## Moving flocks and birds

Open **Quick forms > Move** (`/quick/move`). Pick a flock, some birds without bands,
or enter bands, and then a place. A place that isn't in the list can be typed, and is
saved as a structure asset that is a location. Incubators aren't in the list.

A flock and a place are two things, and a move can change either or both:

| Entry | What it saves |
| --- | --- |
| A flock to a place | A log with the new place for the flock and the flocks inside it. Its birds follow |
| This is its home | The home of the flock, which also shows on its page |
| Banded birds to a place | A log with their new place. They stay in their flock |
| Young without bands to a place | The same. If only some moved, they get their own head count. Going outside asks about banding |
| Adults without bands, all or some | The same number less in one head count and more in the other. They are added to the flock's head count if they are in the same place and not on hold. Otherwise they keep their own |
| Yes, they join a flock | The same log also puts them in that flock |
| Change their flock too, without a place | A log that puts them in that flock, and where it is. This also takes back a bird that was sold, missing or archived by mistake |

**Joining is asked** when the place is the home of another flock, or another flock is
there now. The move isn't saved without an answer. It isn't asked when birds go back
to their own flock. If a whole flock joins, it becomes part of the other one, like a
goose pair, and it can become a flock of its own again the same way.

**Where a bird is:** farmOS takes the last move of the bird or of its flock,
whichever is later. So when a flock moves, a bird that is kept somewhere else would
seem to go along. The form therefore saves a second log that says it stayed, unless
the box to bring those birds is ticked.

A flock counts the same birds before and after a move to a place, because only
joining changes who is in it. As with other forms, a move can't be dated before the
last one of the same birds.

## Medicine and holds

Open **Quick forms > Medicine** (`/quick/medicine`). It saves one medical log with
the birds or flocks, the product, the dose, the first and last day, and the days to
wait for eggs and for birds. While something is on hold, it shows on top of the
daily round.

**The days to wait are never filled in or suggested.** They come from the product
label or a vet, and the form asks which. In the US:

- The label counts only when the medicine is used as the label says. Another
  species, another use, another dose or another way to give it is extralabel use
  ([21 CFR 530.3(a)](https://www.ecfr.gov/current/title-21/chapter-I/subchapter-E/part-530)).
- For extralabel use in food animals, a vet must be involved and sets the time to
  wait ([FDA](https://www.fda.gov/animal-veterinary/animal-health-literacy/talk-you-treat),
  21 CFR 530.11 and 530.20(a)(2)). So if the label doesn't cover ducks or geese that
  lay, ask a vet.
- Some drugs may not be used that way in food animals at all, whatever the wait
  (21 CFR 530.41). This form doesn't check for them.

### The days on hold

With L the calendar day of the last dose and W the days to wait:

- On hold: from the first dose up to and including day L + W
- Free: from day L + W + 1

This is never too short. A dose at any time of day L is W × 24 hours old at the same
time of day L + W, and the first free day starts after that. It is at most 24 hours
too long. For example, a last dose on January 2 with 10 days holds up to January 12,
and January 13 is free. (These numbers are made up to show the sum.)

If L or W isn't known, the hold has no end. With W = 0 the hold covers the days of
the treatment. If the label or the vet says that eggs can be sold during it, clear
the hold.

### Which eggs

What counts is the day an egg was laid and not the day it is sold. An egg laid on
hold stays on hold after the hold ends.

Eggs are recorded for a flock, so nobody knows which bird laid one. With T the
treated birds and B(f, d) the birds in flock f on day d, including the flocks inside
it, the eggs that f laid on day d are on hold when T ∩ B(f, d) isn't empty:

- One treated farm duck puts the eggs of all farm ducks on hold.
- If the duck is kept apart from the first dose on, only the eggs of the place it is
  in are on hold. If it goes back too early, its flock is on hold from that day.
- If it was taken out later, its flock is on hold up to and including that day.
- One treated goose puts the eggs of its pair on hold, and the eggs that were
  recorded for the geese without a nest. Another pair's eggs stay free.
- A treated bird that is moved to where another flock lives, without joining it, puts
  that flock's eggs on hold too. That is from the day it comes up to and including the
  day it leaves. Its own flock stays on hold.
- A drake or gander puts no eggs on hold, if the sex is on record.

With P(b, d) the flocks with birds in the place where b is on day d, or none if b is
where its own flock lives, the full rule is: the eggs of f are on hold on day d when
some treated b is in B(f, d), or f is in P(b, d). A treated bird can only have laid an
egg where it was, so no other flock's eggs can be from it.

Two flocks with the same home are taken to have their own nests. If they share nests,
they should be one group asset. Being alone in a pen doesn't free the eggs of a bird's
own flock. For that, it has to be in a flock of its own, such as a sick pen.

**Hatching eggs** follow the same rule, because whoever buys them can still eat
them. Setting your own eggs isn't stopped. Ask the vet whether the medicine affects
the hatch. Ducklings from such eggs are not put on hold by themselves.

### Which birds

A bird is on hold if it was treated itself, or was in a treated flock on a day from
the first to the last dose. This follows it to another flock, and follows young when
they are split up or banded. Birds that only share a pen with a treated one are free.
A female is on hold until both waits are over, because the buyer would get her eggs.
For a male only the days for birds count.

### Changing a hold

A new last dose or a longer wait can be entered at any time. Ending a hold earlier
takes a reason. **Clear** ends it as of today, so eggs laid before today stay on
hold. **Entered by mistake** removes it, along with a move to another flock that was
entered with it. The log keeps every earlier version.

Only medicine that is entered on this form makes a hold. A medical log that is added
elsewhere in farmOS doesn't.

On farmOS's own log pages, workers can't delete medicine that was entered on this form,
or change its birds, date or status, because those decide what is on hold. They use
this form instead, which asks for a reason. A manager can still do both.

## Sales

Open **Quick forms > Sales** (`/quick/sales`). Only what was sold and how many is
needed. The buttons fill in the egg sales that were made most often in the last 50,
so a usual sale is one tap and Save.

| Entry | What it saves |
| --- | --- |
| Eggs | A sale log with the number, and the flock if it is known |
| Ducklings and goslings | A sale log that lowers their head count. If their hatch was never entered, it only names the flock |
| Adult stock without a band | A sale log that lowers the number of birds without bands in the flock you choose. If the flock has no such number on record, the log only names the flock |
| Adult stock, by band | A sale log that takes the birds out of their flock, and archives them. It is the same log that the Birds form makes |
| Adult stock, by a band that isn't on record | The same as without a band, with the band in its name and notes. It takes a tick once there are banded birds on record, because the band could be mistyped |
| Not on record, without a known flock | A sale log that changes no bird |
| Promised for a later day | The same log, but pending. It changes no bird until it is handed over |

A price is for everything in that part of the sale, in the currency of the settings. A buyer's name is
optional, and nothing else about the buyer is asked. What was promised for today or
earlier shows on the daily round. Selling eggs doesn't change an inventory of eggs.

### Price list

Prices are set at `/farm/settings/waterfowl`, for eggs, young and adult stock. Each can
be for one breed and from an age on, and for one or for several, such as $5 for 12.
The Sales form fills in number × price ÷ for how many, rounded to a cent. A total
that you type is left alone. A price for the breed goes before one for any breed, and
among those the one for the oldest age that the birds have reached counts. Adults and
eggs are sold from a flock, so only a price without a breed is used for them.

### Selling something on hold

A sale of something on hold is refused, with what is on hold and why. If it is sold
anyway, enter why under **Sell something on hold**. The reason and the holds are kept
in the notes of the sale.

Eggs are checked by the days they can have been laid. With S the day of the sale and
K the most days that eggs are kept (45 until you change it at
`/farm/settings/waterfowl`), those are the days from S − K to S. Entering the first or
last day they were laid narrows that down, and so does the flock. Without a flock, a
hold on any flock counts. Birds are checked on day S.

A promise is checked twice. When it is made, only the day it is promised for counts,
because its eggs can still be laid. When it is handed over it is checked like any
other sale, because a treatment can have started since.

Workers enter sales only on this form, because farmOS's own log pages don't check what is
on hold. There they can't add or copy a sale, or change the status of a promise. They can
still correct or delete a sale they entered. A manager can use both.

Birds aren't set aside for a promise. So its card says when a bird is no longer on
record, when a band is promised twice, or when fewer young are left than all promises
together, counted from the first one due.

### Why not the Ledger module

[farmOS Ledger](https://www.drupal.org/project/farm_ledger) also has a sale log, but
it doesn't know about flocks, head counts or holds, and it has to be installed
separately. The log type here has its own ID, so both can be used on one site.

## Currency and weight

These are set at `/farm/settings/waterfowl`. A new site starts with US dollars and lb.

| Setting | Used for | Fixed after |
| --- | --- | --- |
| Currency, such as USD | The unit of each price and cost | The first sale with a price, or purchase |
| Sign, such as $ | In front of each amount. A record keeps the sign it was saved with in its name | Never |
| Weight, lb or kg | Feed that is bought or left. How long feed lasts counts only what was fed in the same unit | The first purchase or count of feed |

Amounts in different units can't be added up, so a unit is fixed once a record has it.
Where the text below says lb, it is the weight that is set. Amounts are in hundredths,
so a currency without cents shows `.00`.

## Purchases

Open **Quick forms > Purchases** (`/quick/purchases`). Each thing that was bought
is saved as a done purchase log of its own, so one can be corrected without the
others. One entry has room for three feeds and three supplies. Where they were
bought, the day and a note are optional, and go on each log.

| Entry | Needed | Optional |
| --- | --- | --- |
| Feed | Which feed, lb a bag, cost for all | Bags. For loose feed, leave it blank and enter all the lb |
| Supplies | What it is, cost for all | How many, and what it is for |

The feeds come from the list at `/farm/settings/waterfowl`. Costs are what was paid
in the currency of the settings, so include the tax if you want it to count. Something free costs 0.

With n the bags, w the lb a bag and C the cost for all:

- Weight = n × w
- Cost a lb = C ÷ (n × w)

For example, 4 bags of 50 lb for $72.00 are 200 lb at $0.36 a lb. The saved log shows
this, which makes a mistyped number easy to spot.

The buttons fill in what was bought most often in the last 50 purchases, with the
cost that was paid last. So a usual purchase is one tap and Save. Tapping a button
twice doesn't enter it twice.

To add a photo of a receipt, open the saved log and edit it.

**This isn't an inventory.** The logs adjust no inventory, and feed that is fed in a
daily round isn't taken off what was bought.

The Ledger module also has a purchase log. The log type here and its fields have
their own IDs, for the same reasons as for sales.

## Flock reports

Open **Flock reports** in the menu (`/farm/waterfowl/reports`). It shows the last 7
days, 30 days, 13 weeks or 12 months, up to today. The 12 months are calendar months,
and the last one ends today. Anything on hold because of a medicine shows on top.

Nothing is stored for the reports. They are worked out from the logs each time, so
correcting a log corrects the report. They rely on the quantity labels, so keep those
when editing a log.

### Eggs per 100 birds, and losses

With e eggs a day and b birds, a flock lays 100 × e ÷ b eggs a day per 100 birds. b is
the average of the head counts in the period, or the birds on record now if nobody
counted. Drakes count as birds, so compare a flock with itself over time.

Losses add up by month, by the flock and place the birds were in, and by cause. A
cause that nobody entered counts as not known.

### One bird, pairs and money

- **Look up a band** is a box on the dashboard (`/farm/waterfowl/band`). `red 5` finds
  that bird, and `5` finds every bird with that number, also one that is gone. It
  shows the age, the parents, the flock, the place, what is on hold and the last 20
  logs.
- **Pair results** (`/farm/waterfowl/pairs`) has a row for each flock inside another
  one, with the eggs, fertility and hatch of a calendar year. Eggs count in the year
  they were gathered, and a batch in the year it was set.
- **Money by month** (`/farm/waterfowl/money`) adds up what was entered on Sales and
  Purchases. The file has one line for each of them, for a spreadsheet. Only those who
  may see sales and spending can open it.

### Photos of birds, and trading cards

Look up a band and open **Trading card**. It shows the newest photo, the breed, the band,
the day it hatched, the parents and the flock. Geese have a blue card and ducks a purple
one. A photo is shown whole, and the number is that of the bird's record.

A bird can have a name. Its card then has the name as the title, and otherwise the band.
Enter it on the card, or as the first of the **Nicknames** on the full record. The record
keeps its own title, so lists and logs go on showing the breed and the band.

**Add a photo** is there for users who may change the bird.
**Print** makes the card 2.5 × 3.5 inches, which fits the usual card sleeves. Adding a
photo there needs a connection.

### What I can sell today

`/farm/waterfowl/for-sale` writes a list for Facebook or a message, with prices from the
price list, to copy or to share. Only those who may see sales and spending can open it.

- Eggs: what is left (see *What is left*), less what is promised and less all eggs
  gathered during a hold on that flock in the last days that eggs are kept. Eggs without
  a flock count as held too. A held egg that was thrown away and entered as used is
  taken off twice, so the list can be too short but not too long.
- Young without bands, by breed and age, less what is promised and what is on hold. What
  was promised before the hatch comes off the young of that batch.
- Adult birds aren't in it, because which ones to sell is up to you.

What was left out is below the text, only for you.

### Unusual deaths

The dashboard and the daily round warn when more birds died in 7 days than chance
explains. A disease often starts that way, and a predator doesn't, so those deaths don't
count. Reports that are still open do.

With D deaths in the 90 days before, λ = 7D ÷ 90 are usual in 7 days (or 7D ÷ the days
since the first entry, if there are fewer). If birds die independently, X deaths in 7 days
follow the Poisson distribution, so

P(X ≥ k) = 1 − Σ (i = 0 to k − 1) e^−λ λ^i ÷ i!

The warning comes at the smallest k with P(X ≥ k) < 0.01, and never for one death. With
λ = 0.5 that is k = 4: P(X ≥ 3) = 0.014 and P(X ≥ 4) = 0.002. If λ = 0, k is
2. The warning names no chance then, nor with less than 28 days before to go by. The
number to call is that of the USDA for sick birds.

### Planning a hatch

`/farm/waterfowl/plan` answers "12 Runners by April 15". The day to set the eggs is that
day less the days of the breed. The number of eggs is the smallest n whose cautious
forecast is at least what you want (see *Promising young before they hatch*):

np − 2√(np(1 − p)(1 + n/N)) ≥ 12, where p = (D + 1) ÷ (N + 2) for D hatched of N eggs

It is the same rule that says how many of those young can be promised once the eggs are
set. With 73 of 100 hatched, that is 24 eggs.

### Shut in for the night

With the latitude and the longitude of the farm in the settings, the dashboard has a
button from 2 hours before sunset until sunrise. One tap saves an observation log, and
the button then says who did it and when. If nobody did after sunset, the dashboard asks.
A night goes from noon to noon. If it was tapped by mistake, delete the log.

### Days to the hatch

The dashboard has an egg for each batch that is set, with the days that are left. It
cracks from 3 days before the hatch, more on the last day, and opens on the day itself.

### The length of the day

With the place of the farm in the settings, the egg chart of the flock reports has a line
for the hours from sunrise to sunset, which laying follows. The bottom is 8 hours and the
top is 16. Each bar takes the day in its middle.

### When predators come

`/farm/waterfowl/predators` counts raids by month and by the phase of the moon. A raid is a
day with a loss to a predator, however many birds it took, because birds lost in one night
aren't independent.

The moon goes by the mean month of 29.530588853 days since the new moon of January 6, 2000
at 18:14 UTC, which is up to 14 hours off. Each phase is a quarter of that month, centered
on its name. So if the moon doesn't matter, each phase has E = n ÷ 4 of n raids. With the
numbers O that there were,

χ² = Σ (O − E)² ÷ E

is over 7.81 by chance less than once in 20 times (3 degrees of freedom). From 20 raids on,
E is at least 5, which this test needs, and the page says whether the moon seems to matter.

### Pen codes

`/farm/waterfowl/pen-codes` prints a QR code for each flock. Scanning it opens the
daily round at that flock (`/quick/daily_round?flock=ID`). The browser draws the codes,
so nothing goes to another site. Print them once phones can reach the site, with the
address that the phones use, because the address is in the code. `js/vendor/qrcode.js`
is qrcode-generator 2.0.4, MIT license, unchanged.

### On a phone

Up to 48rem wide, the dashboard leaves out the map, the tables with tasks and the
totals. It lists what is late or comes up within 14 days instead, and each line opens
the form where that is done. The last link shows everything.

**Daily round** is the wide button on top. Forms that are used rarely are under **More**.
If **Open the dashboard after a login** is on in the settings, a login opens the
dashboard, or the page that asked for the login. On **Hatch results**
each row is a card.

### Air photos on the map

Maps can show air photos that the site serves by itself, so the farm has a map
background without internet. OpenStreetMap stays underneath and fills in around
the photos when there is internet. Each photo is a layer in the group "Air
photos" of the map's list of layers, and a layer higher in the list covers the
ones below it.

`scripts/air_photos.py` cuts one photo into map tiles. For a farm in the United
States, two free sources are:

- NAIP, from the USDA. It has no copyright. The
  [Planetary Computer](https://planetarycomputer.microsoft.com/dataset/naip)
  lists the GeoTIFF files for a place.
- The state's GIS office. Many have an ArcGIS image server, whose address ends in
  `/ImageServer`. Check that its terms let you keep a copy.

Commercial maps such as Google or Mapbox don't allow copies like this.

```sh
pip install rasterio pillow
python3 scripts/air_photos.py https://example.com/photo.tif air-photos/naip-2023 \
  --area -94.01 35.01 -94.00 35.02 \
  --title "Summer 2023" --attribution "USDA NAIP, September 2023" --visible
```

Photos of one place can lie a meter or two apart. To line them up, take the most
exact one as the reference, measure how far the same spot on the ground lies from
it in the others, and make those again with `--shift EAST NORTH`, in meters. Measure
at road edges, driveways and slabs. Roofs and treetops lean away from the plane, so
they can still differ a little after the ground lines up.

Copy the folder `air-photos` into the public files of the site
(`web/sites/default/files`), let the web server read it, and run `drush cr`. To
take a photo away, delete its folder and run `drush cr`. Anyone who can reach the
site can open the tiles without signing in, as with other public files. The area
is rounded outward to whole tiles, and one square kilometer takes about 4 MB for
each photo at zoom level 19.

### Warning of a missing backup

The backup runs outside this site. If it writes the time of each good backup to a file,
in seconds since 1970, the dashboard warns once that is more than 36 hours ago. It also
warns if the file can't be read. Let the web server read that one file, and name it in
`settings.php`:

```php
$settings['farm_waterfowl_backup_file'] = '/path/to/last-ok';
```

### Housekeeping

farmOS needs its cron to run, to look for security updates and to trim logs and old
temporary files. If the server has no schedule for that, this runs it once a day, after a
page was opened:

```sh
drush en automated_cron
drush config:set automated_cron.settings interval 86400
```

### A missing day is not a zero

With R the days in the period that have an entry, and x(d) the eggs or feed on day d:

- Average a day = Σ x(d) ÷ |R|, with the sum over the days in R

For example, 30 eggs on Monday, nothing entered on Tuesday, a typed zero on Wednesday
and 36 on Thursday give (30 + 0 + 36) ÷ 3 = 22 a day. Counting Tuesday as zero would
give 16.5. This example is one of the tests. The page always shows |R| beside the
average, and a day without an entry is grey in the chart. A bar for a week or a month
is the same average over its own days.

This is a fair average if the days that were missed are like the others. For feed it
also needs each entry to be the feed of that day. Filling a feeder for three days and
entering it once makes the average three times too high.

### What each part counts

| Part | What is added up |
| --- | --- |
| Eggs | Table, hatching and cracked eggs in done harvest logs. Eggs of a pair count for the flock that the pair is in now |
| Feed | Done input logs, by the set of flocks that ate together. Units are kept apart |
| Birds on record | Birds with a band + head counts of young without bands, now |
| Average count | The running average of the counts from daily rounds, with how many there are and the lowest and highest. Without a recent count it is the last one. It is only shown, and never added up |
| Died, Missing | What was entered on the Birds form or a band check. For a banded bird, only if nothing happened to it since, so a bird that came back isn't a loss |
| Hatches | Batches whose hatch finished in the period, with the same rates as Hatch results |
| Sales | Done sales. Promises count when they are handed over. Income is what was entered, without costs. Birds that were sold before the Sales form existed have no sale log, so they aren't in it |
| Spending | Done purchases, on the day they were bought. For each feed, cost a lb = Σ cost ÷ Σ lb. That weighs each price by the lb bought at it, which an average of the prices wouldn't |

Feed per dozen eggs isn't shown. For flocks that eat together it would be one number
for all of them, and it is only right if both feed and eggs are entered every day.

## Why a round is never lost or saved twice

This holds for the other forms too.

1. Pressing Save writes the round, with a new random ID, to the phone's storage.
   Only then is it sent.
2. The server saves the round in one database transaction. The first step
   inserts the ID into a table where IDs are unique. So either everything is
   saved together with the ID, or nothing is.
3. The phone deletes its copy only when the server answers with that same ID.

If a request is lost, the phone still has the round and sends it again. If only
the answer is lost, the second insert of the ID fails, nothing new is saved, and
the server confirms the round. By 1 and 3 there is always a copy somewhere, and
by 2 there is never more than one on the server.

This has limits. The page must already be open to enter a round without a
connection. Rounds that haven't been sent yet are lost if the browser's data is
cleared. They are sent only while the page is open, for the user who entered
them.
