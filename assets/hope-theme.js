document.addEventListener('DOMContentLoaded', () => {
  const button = document.querySelector('.global-toggle');
  if (!button) return;
  const set = hidden => {
    document.body.classList.toggle('menu-hidden', hidden);
    button.setAttribute('aria-expanded', String(!hidden));
  };
  set(window.matchMedia('(max-width: 760px)').matches);
  button.addEventListener('click', () => set(!document.body.classList.contains('menu-hidden')));
});
