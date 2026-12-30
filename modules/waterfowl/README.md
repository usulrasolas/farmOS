# Waterfowl

Adds a **Daily round** quick form for recording a whole round of the flocks on
one page: feed, eggs, an estimated bird count, and any problem. It is laid out for a
phone. It doesn't change any other farmOS module.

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

Users need permission to create harvest and observation logs, and to see assets,
logs and quantities. Feed boxes show only to users who may create input logs. The farmOS Worker and Manager roles have it.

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

## Why a round is never lost or saved twice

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
