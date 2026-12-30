# Waterfowl

Adds two quick forms that are laid out for a phone:

- **Daily round** records a whole round of the flocks on one page: feed, eggs, an
  estimated bird count, and any problem.
- **Incubation** sets eggs, shows what is due, and records candling and hatches.

It doesn't change any other farmOS module.

## Setting up

1. Enable the module (`drush en farm_waterfowl`).
2. Add a **group asset** for each flock. Every group that isn't archived shows
   on the form.
3. To record eggs by breeding pair or trio, add a group for each one and assign
   it to its flock with a group assignment log. It then shows under that flock.
   Eggs that can't be matched to a pair go in the flock's own boxes.
4. To record feed, open **Setup > Settings > Waterfowl**
   (`/farm/settings/waterfowl`) and add a feeding group for each set of flocks
   that eat together, with the unit you measure in. The same page has the list of
   feeds to pick from.
5. Open **Quick forms > Daily round** (`/quick/daily_round`).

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
a bird's own record. A death is also only reported here: archive the bird's
record, or adjust the inventory, when closing the problem.

Feed for flocks that eat together is known only as a total, so feed per dozen eggs
can be worked out for the feeding group and not for one flock in it. Feed logs
don't reduce a feed inventory.

If the feeds or the feeding groups change, a phone that still has the old page open can't
save its feed amount under the new settings. The user is asked to enter it again.

## Incubation

Open **Quick forms > Incubation** (`/quick/incubation`). There is a card for each
batch in the incubator, with the one that is due first on top, and a card to set
new eggs. A batch is a number of eggs of one breed, from one flock, set on one
day. Batches set on different days can share an incubator.

Every box is optional. A blank saves nothing, and a typed zero is saved as zero.

| Entry | What it saves |
| --- | --- |
| Set eggs | An egg batch asset with the flock as its parent, a done log with the number set, and pending logs for candling, the move to the hatcher and the hatch |
| Clear, Stopped growing | The candling log, marked done. Entered with the move, they are saved on that log |
| Moved to the hatcher | The move log, marked done |
| Hatched | The hatch log, marked done, and one animal asset with a head count for the young, with the batch as its parent. The batch is archived |
| Hatched, with More may still hatch | The same, but the batch stays open for another count, which adds to the same animal asset |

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

## Why a round is never lost or saved twice

This holds for incubation entries too.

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
