(() => {
  const menu = document.querySelector('#store-menu');
  if (!menu || !menu.showModal) return;

  const header = menu.parentElement;
  const nav = header.querySelector('.site-nav');
  const tools = header.querySelector('.site-tools');
  const mobile = matchMedia('(max-width: 54rem)');

  function updateLayout() {
    menu.close();
    if (mobile.matches) {
      menu.append(nav);
    } else {
      header.insertBefore(nav, tools);
    }
    header.classList.toggle('has-drawer', mobile.matches);
  }

  header.querySelector('.menu-open').addEventListener('click', () => menu.showModal());
  menu.addEventListener('click', event => {
    if (event.target.closest('a, .menu-close') ||
        event.clientX >= menu.getBoundingClientRect().right) {
      menu.close();
    }
  });
  mobile.addEventListener('change', updateLayout);
  updateLayout();
})();
