# Unseenies: story bible

The canonical lore, voice and rules of the world. Game rules that follow from the story are marked **[rule]** and are the target for the implementation. Items marked **[built]** already exist in the code; everything else is design only. In-game copy lives in `js/lore.js`.

> **They were always here. We just couldn't see them. Now we can, and they need a lift.**
>
> Motto: *Leave the world more interesting than you found it.*

---

## 1. Premise

Small, curious creatures called **Unseenies** have always lived alongside us, invisible to the eye. Until recently each one was **place-bound**: rooted to one corner, doorway or bench for centuries, with no idea that "elsewhere" existed.

Then researchers calibrating phone positioning found "noise" that moved, remembered places and sometimes seemed to look back. It wasn't noise. They built **the Lens** to tune in. Someone put a Lens-tagged phone in a pocket, walked an Unseenie across a street, and it lit up. It had never been anywhere new.

Now they are curious and cannot stop wanting to see more. But an Unseenie only moves when someone carries it.

## 2. Glossary

| Word | Means | In the code |
|---|---|---|
| Unseenies | the creatures | `unseenie` category |
| Glints | the gold and gems they leave behind when happy | static pickups (replaces carryable `treasure`) |
| Gold | spendable currency; comes from Glints, legs and missions; decays if idle | points, split from XP |
| Gems | rare, non-decaying collectibles; trophies | |
| Trailmates | the players | players |
| the Lens | the app; the technology that lets us see them | |
| guardian | the Trailmate currently carrying an Unseenie | custody contract |
| vitality | an Unseenie's life force; drains while held | contract deadline |
| fading | what happens at zero vitality; never death | expiry |
| genome | the inheritable traits an Unseenie carries | `genome_json` |
| founder | a seeded Unseenie with no parents | curated spawn |

## 3. Why they need us now

Three facts together explain the whole game:

1. **They can't move on their own.** Only a carried Unseenie travels. The ones passed between many people stay bright; the ones kept on a shelf fade.
2. **They love us too much.** An Unseenie adores humans, but exposure to the *same* human for too long drains its life force, like a hug that never ends. Kind guardians hand them on. This is why custody has a deadline and why the best carry is a relay.
3. **They can't make new Unseenies alone.** A new one only emerges when two Unseenies from *different places* meet. Place-bound populations are dwindling and inbred, so carrying is **gene flow**. Moving one is how the species survives.

So a Trailmate is a courier, a matchmaker and a friend, and the best thing to do with a friend you love is let them go and meet someone new.

## 4. Vitality and fading

*Status: not built yet. The custody deadline and expiry exist and stand in for it.*

- **[rule]** Vitality drains during custody and recovers while an Unseenie rests in the world or moves between *different* people. It is the visible face of the custody deadline.
- **[rule]** At zero vitality an Unseenie **fades**: it dims and returns to its origin. It never dies. A faded Unseenie cannot be bred until it recovers; it recovers with time at rest, faster in new hands.
- **[built]** The deadline, expiry (−25 gold, return to origin) and surrender (no reward, no penalty) already exist. Fading is the story name for expiry.
- **[rule]** Exposure to the same player accumulates. Re-collecting your own release earns nothing (existing rule); the story now says why: it's too much of you.
- **Voice:** an Unseenie never accuses the guardian. It gets quieter and asks, gently, to be passed on.

## 5. Glints (gold and gems)

*Status: not built yet. The carryable `treasure` category still exists and is what spawns today.*

Unseenies leave **Glints** when they are happy, meaning after a good journey. In other words, they poop gold and gems; the polite word is Glints.

- **[rule]** Glints are **static**. Walk within range and tap to collect. They have no custody, deadline or release.
- **[rule]** Each completed, reward-eligible leg leaves **one Glint** at the release spot. Its kind (gold or a gem) and size come from the Unseenie's genome. Flagged legs (under 60 s, own-release recollection, pair or revisit abuse) leave nothing. Supply is therefore bounded by real transport.
- **[rule] Pay-it-forward.** The Glint is a thank-you for the *next* person. The carrier of that leg cannot collect it for **24 hours**. It shows dimmed and translucent, labeled *"left for the next Trailmate"*, then brightens. After 24 h anyone can collect it, including the carrier. Uncollected Glints expire after about 3 days.
- **[rule]** A player can collect at most **3 Glints from the same carrier in 7 days**.
- **[rule]** A Glint is worth roughly 20–40% of the carrier's leg reward, so collecting someone else's never beats carrying.
- Seeded Glints may also sit at curated places.
- **Gold** is spendable and decays when you're idle (section 8). **Gems** don't decay, aren't spent normally, and are collectible; their rarity comes from genome mutations.
- **Caches (player-made):** a player can fund a static stash from their own gold, optionally locked behind a riddle or location challenge. Finders take the gold, so it is a transfer, not new gold. This replaces the carryable "challenge drop".

## 6. The Unseenie genome

*Status: **built** (`api/lib/genetics.php`, `GENETICS` in `api/config.php`). Pattern and accessory are stored and shown as traits but have no art overlay yet; glint kind/size/hardiness do not affect gameplay yet.*

Every Unseenie has a genome: a short list of genes, each stored as a **pair of alleles**. The visible trait (phenotype) is decided by dominance; hidden recessive alleles can reappear in children.

| Gene | Effect | Notes |
|---|---|---|
| species | which art renderer | inherits one parent's; no morphing |
| primary color, accent color | palette | blends, with drift |
| pattern | spots, stripes, plain… | |
| accessory | hat, scarf, bow… | layered art |
| temperament (2–3) | voice, diary prompts | section 7 |
| glint kind | gold, ruby, emerald, … | rare ones come from mutation |
| glint size | how big its drops are | small effect |
| hardiness | how slowly vitality drains | small effect |

- **Inheritance [rule]:** a child takes one random allele from each parent per gene.
- **Mutation [rule]:** each gene has about a **3% chance** to take a brand-new allele (a new color shift, a rare glint kind, an unusual temperament). Rare traits are the point; they make some Unseenies treasured.
- **Founders:** seeded Unseenies have randomly generated genomes at curated places, so the world starts with diversity.
- **Lineage:** every Unseenie records `parents` and `generation`. The passport shows a family tree.
- **Gameplay effects stay small** (glint size, hardiness). Most of the genome is flavor, so tuning it doesn't break the economy.

## 7. Temperament and voice

*Status: **built** for the deadline lines (`UNSEENIE_VOICES`, all six temperaments, five stages). Diary prompts per temperament are not built.*

Each Unseenie has its own personality, drawn from its temperament genes. Temperament selects the lines it says as vitality drops and the diary prompt you see on release. Players should be able to tell who is talking without a name.

| Temperament | Sounds like | Early line | Late line |
|---|---|---|---|
| Curious | asks questions, notices details | "What's that building? Can we go see?" | "I could keep looking forever. But someone else should see this too." |
| Shy | short, apologetic | "Oh. Hello. Thank you for lifting me." | "I think... you should pass me on. Sorry." |
| Cheerful | exclamations, plans | "Today's going to be great!" | "That was the best! Let's find someone to tell!" |
| Grumpy | dry, secretly fond | "Fine. Walk. I suppose I'll look." | "Don't get used to this. Hand me over." |
| Restless | wants speed and distance | "Further! There's so much more!" | "More, but with someone new." |
| Dreamy | poetic, drifty | "The light here is a different color." | "I'm getting thin. Take me to someone with warm hands." |

**[rule]** Lines are written per temperament per stage of vitality (about six each). When an Unseenie has two temperaments, it alternates. A dominant temperament carries to children more often.

**Voice guide:** warm, a little funny, never guilt-tripping, never gross about Glints. They are gifts, not waste.

## 8. Economy in the story

- **Gold** replaces points as the spendable currency; **XP** is separate, never spent, never decays. **[rule]**
- **Faucets:** completed legs, mission progress and completion, collected Glints. All capped at **400 gold per rolling 24 h**. **[built]**
- **Sinks:** breeding (100), creating other items, expiry penalty (−25, **[built]**), and **decay**.
- **Decay [rule]:** gold loses its glow when you stop moving. Any rewarded leg, Glint pickup or completed mission resets the idle clock. After 2 idle days you lose about 5% per day. The first 50 gold never decays. Gems and XP never decay.
- Decay is written as append-only `decay` ledger rows, keyed `decay:{player}:{day}`, applied lazily on the player's next call and in the maintenance tick.

## 9. Breeding

*Status: **built** (`create` with `parents`). The parent cooldown is 24 h, which is why a parent on a 24 h contract can't breed twice: it has to be on a longer one.*

New Unseenies are no longer bought off a menu. To bring one into the world:

1. **[rule]** You must be **carrying two Unseenies** (the parents). Capacity is 3, so you give up slots and drain both while you do it.
2. Neither parent may be faded, and each has a **cooldown** after breeding.
3. You pay **100 gold** and name the newborn.
4. The newborn appears where you stand, with a genome built from both parents, plus a chance of mutation.
5. Both parents stay in your custody, continuing their contracts.
6. The newborn starts at generation `max(parents)+1`, with a custody policy chosen at creation (as today).

Anti-abuse: the existing creation rate and density limits, per-IP signup limits, the cost, parent cooldowns and the carrying requirement. Unseenies with the same parent (siblings) can breed, but inbreeding makes odd mutations more likely: a lore reason not to loop one family.

## 10. Tone and rules of the world

- Warm, curious, light humor. Never grim; nobody dies, nothing is lost forever.
- Reward kindness and passing on. Keeping is the failure mode, but never punished harshly.
- Unseenies love us; the drain is not anyone's fault.
- The Lens is a tool, not a character. No named villains yet.
- Vocabulary is consistent: Unseenie, Glint, Trailmate, the Lens, guardian. Don't say "companion", "treasure", "player" or "pet" in-game.

## 11. Open questions

- Who are the researchers, and what do they want? (matters for any later AI game master)
- Is there a first Unseenie, and a "first carry" story? (potential event or achievement)
- What are the rarest mutations and who gets to name them?
- Do gems have a use beyond collecting (e.g. boosting mutation chance)?
- Should messages, artifacts and quest items stay carryable, or become static or Unseenie-adjacent?

## 12. Build order

1. ~~Story copy: intro scenes, `STRINGS`, and the `lore.js` vocabulary.~~ Done (seven intro scenes).
2. ~~Genome, founders, lineage and breeding, with a creation flow that picks two carried parents.~~ Done.
3. Vitality and fading, with temperament-driven voice lines.
4. Glints (static), the 24 h carrier lock, the pair cap, gold/XP split and decay.
5. Caches, gems and rare mutations.
