// The in-world story and vocabulary, in one place so the copy is easy to tune.
//
//   Unseenies  the creatures (the "unseenie" category in the data model)
//   Glints     the gold and gems they leave behind when they're happy (the "treasure" category)
//   Trailmates the players
//   the Lens   what the app is: the technology that lets us see them
//   guardian   the Trailmate currently carrying an Unseenie (unchanged mechanic)
//
// The full story, rules and voice live in docs/STORY_BIBLE.md. Keep this file in step with it.

export const VOCAB = {
  creature: 'Unseenie', creatures: 'Unseenies',
  glint: 'Glint', glints: 'Glints',
  player: 'Trailmate', players: 'Trailmates',
  lens: 'the Lens',
};

export const TAGLINE = 'They were always here. We just couldn\'t see them. Now we can, and they need a lift.';
export const MOTTO = 'Leave the world more interesting than you found it.';

// First-launch story. `scene` picks the canvas animation in views/intro.js.
export const INTRO = [
  { scene: 'ghosts', title: 'Look closely.',
    text: 'Every street you\'ve ever walked down has been crowded. You just couldn\'t see who was in it.' },
  { scene: 'lens', title: 'Then we built a lens.',
    text: 'Researchers calibrating phone positioning kept finding "noise" that moved, remembered places, and sometimes seemed to look back. It wasn\'t noise. So we built the Lens to tune in.' },
  { scene: 'reveal', title: 'Meet the Unseenies.',
    text: 'Small, curious, and rooted to one spot for centuries. Each one has a name, a temper, and no idea there was anywhere else to go.' },
  { scene: 'stuck', title: 'They can\'t move on their own.',
    text: 'The first Unseenie anyone carried lit up: it had never been anywhere new. Now they all want to see more, but an Unseenie only moves when someone carries it.' },
  { scene: 'love', title: 'They love us. A little too much.',
    text: 'Stay with one human too long and an Unseenie starts to fade. It\'s nobody\'s fault. The kindest thing you can do is pass it on.' },
  { scene: 'glints', title: 'Happy Unseenies leave gifts.',
    text: 'After a good journey they leave Glints behind: gold and gems, for whoever comes next. Never for the one who carried them. That\'s how they say thank you.' },
  { scene: 'relay', title: 'That\'s where you come in, Trailmate.',
    text: 'Carry one somewhere new and pass it on. When two from different places meet, a new Unseenie is born, and that\'s how they survive. Every place they visit glows a little brighter.' },
];

export const STRINGS = {
  emptyRadar: 'The glow here is quiet. Walk a little, or leave something for the next Trailmate.',
  emptyCarry: 'Your hands are empty. Open the Lens and see who needs a lift.',
  emptyFeed: 'Follow the Unseenies you meet, or help two of them meet. You\'ll hear here when they travel, meet new guardians, become parents or finish a mission.',
  passportFoot: 'Every Unseenie travels the real world with the help of Trailmates. Join in.',
  howItWorks: 'You never own an Unseenie. You become its guardian for a while: carry it at least the required distance before it starts to fade, then release it somewhere new. Points come from completed legs and missions. Carry two Unseenies together and you can introduce them: spend points and a new one is born, with a mix of their traits and the occasional surprise.',
  breedingHint: 'New Unseenies are born when two meet. You need to be carrying both.',
};
