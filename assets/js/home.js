const root = document.documentElement;
const theme = document.querySelector('#theme');
const menu = document.querySelector('#toggle');
const links = document.querySelector('#links');
theme.setAttribute('aria-pressed', root.dataset.theme === 'dark');
theme.onclick = () => {
  const dark = root.dataset.theme !== 'dark';
  root.dataset.theme = dark ? 'dark' : 'light';
  theme.setAttribute('aria-pressed', dark);
  try { localStorage.setItem('chms-theme', root.dataset.theme); } catch {}
};
function setMenu(open) {
  menu.setAttribute('aria-expanded',open);
  links.classList.toggle('open',open);
}
menu.onclick = () => setMenu(!links.classList.contains('open'));
document.addEventListener('click', e => { if (!menu.contains(e.target)) setMenu(false); });
document.addEventListener('keydown', e => {
  if(e.key === 'Escape' && links.classList.contains('open')) {setMenu(false);menu.focus();}
});
document.addEventListener('focusin', e => {
  if(!menu.contains(e.target) && !links.contains(e.target)) setMenu(false);
});
menu.addEventListener('click',()=>{if(links.classList.contains('open')) links.querySelector('a').focus();});
function showPrivacy() {
  if(location.hash === '#privacy') document.getElementById('privacy').open = true;
}
showPrivacy();
window.addEventListener('hashchange',showPrivacy);
document.querySelector('[href="#privacy"]').addEventListener('click',()=>document.getElementById('privacy').open=true);
const sections = Array.from(links.children, a => [a,document.querySelector(a.hash)]);
function highlight(){
  let current = sections[0][0];
  for(const [a,section] of sections) if(section.getBoundingClientRect().top <= 140) current = a;
  if (innerHeight+scrollY >= root.scrollHeight-3) current = sections.at(-1)[0];
  for(const [a] of sections) {
    if (current===a) a.setAttribute('aria-current','location');
    else a.removeAttribute('aria-current');
  }
}
highlight();
window.addEventListener('scroll',highlight,{passive:true});
