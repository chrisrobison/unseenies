// The in-world story and vocabulary, in one place so the copy is easy to tune.
//
//   Unseenies  the creatures (the "companion" category in the data model)
//   Glints     the loose sparks they leave behind: coins, gems, treasure
//   Trailmates the players
//   the Lens   what the app is: the technology that lets us see them
//   guardian   the Trailmate currently carrying an Unseenie (unchanged mechanic)

export const VOCAB = {
  creature: 'Unseenie', creatures: 'Unseenies',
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
    text: 'Small, curious and as old as the places they come from. Each one has a name, a story, and somewhere it needs to go.' },
  { scene: 'stuck', title: 'They can\'t get there alone.',
    text: 'Nobody knows why, but an Unseenie only moves when someone carries it. The ones passed between many people stay bright. The ones kept on a shelf fade.' },
  { scene: 'relay', title: 'That\'s where you come in, Trailmate.',
    text: 'Find one. Carry it somewhere new. Pass it on, with a note for whoever\'s next. Every place it visits glows a little brighter.' },
];

export const STRINGS = {
  emptyRadar: 'The glow here is quiet. Walk a little, or leave something for the next Trailmate.',
  emptyCarry: 'Your hands are empty. Open the Lens and see who needs a lift.',
  emptyFeed: 'Follow the Unseenies you meet, or bring one into the world yourself. You\'ll hear here when they travel, meet new guardians or finish a mission.',
  passportFoot: 'Every Unseenie travels the real world with the help of Trailmates. Join in.',
  howItWorks: 'You never own an Unseenie. You become its guardian for a while: carry it at least the required distance before its deadline, then release it somewhere new. Points come from completed legs and missions, and you spend them to bring new Unseenies into the world.',
};
