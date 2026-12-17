(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.urbanstyleChat = {
    attach(context) {
      once('urbanstyle-chat', '[data-urbanstyle-chat]', context).forEach((widget) => {
        const launch = widget.querySelector('.urban-chat__launch');
        const panel = widget.querySelector('.urban-chat__panel');
        const close = widget.querySelector('.urban-chat__close');
        const messages = widget.querySelector('.urban-chat__messages');
        const form = widget.querySelector('.urban-chat__form');
        const input = form.querySelector('input');
        const submit = form.querySelector('button');
        const status = widget.querySelector('.urban-chat__status');
        const orderQuestion = widget.querySelector('[data-order-question]');
        let sending = false;
        try {
          sessionStorage.removeItem('urbanstyle.chat.history.v2');
        }
        catch {
          // Private chat messages do not depend on browser storage.
        }

        function addMessage(text, fromCustomer) {
          const message = document.createElement('p');
          message.className = fromCustomer
            ? 'urban-chat__message urban-chat__message--customer'
            : 'urban-chat__message';
          message.textContent = text;
          messages.append(message);
          messages.scrollTop = messages.scrollHeight;
          return message;
        }

        // Mobile keyboards can shrink the visual viewport without resizing the page.
        const viewport = window.visualViewport;
        function fitPanel() {
          const height = viewport?.height ?? window.innerHeight;
          const offset = window.innerHeight - height - (viewport?.offsetTop ?? 0);
          panel.style.setProperty('--chat-height', height + 'px');
          panel.style.setProperty('--chat-offset', Math.max(0, offset) + 'px');
          panel.classList.toggle('is-short', height < 350);
        }

        function setOpen(open) {
          panel.hidden = !open;
          launch.setAttribute('aria-expanded', String(open));
          if (open) {
            fitPanel();
            viewport?.addEventListener('resize', fitPanel);
            viewport?.addEventListener('scroll', fitPanel);
            messages.scrollTop = messages.scrollHeight;
            input.focus();
          }
          else {
            viewport?.removeEventListener('resize', fitPanel);
            viewport?.removeEventListener('scroll', fitPanel);
            launch.focus();
          }
        }

        launch.addEventListener('click', () => setOpen(panel.hidden));
        close.addEventListener('click', () => setOpen(false));
        orderQuestion.addEventListener('click', () => {
          if (!sending) {
            input.value = '¿En qué estado está mi último pedido?';
            form.requestSubmit();
          }
        });
        window.addEventListener('pagehide', () => {
          messages.replaceChildren();
          input.value = '';
        });
        window.addEventListener('pageshow', (event) => {
          if (event.persisted) {
            window.location.reload();
          }
        });
        panel.addEventListener('keydown', (event) => {
          if (event.key === 'Escape') {
            setOpen(false);
          }
        });

        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          const message = input.value.trim();
          if (sending || !message) {
            return;
          }
          sending = true;
          submit.disabled = true;
          orderQuestion.disabled = true;
          input.value = '';
          const pending = addMessage(message, true);
          status.textContent = 'Respondiendo…';
          const controller = new AbortController();
          const timer = window.setTimeout(() => controller.abort(), 50000);
          try {
            const tokenResponse = await fetch(widget.dataset.tokenEndpoint, {
              credentials: 'same-origin',
              cache: 'no-store',
              signal: controller.signal,
            });
            if (!tokenResponse.ok) {
              throw new Error('No CSRF token');
            }
            const response = await fetch(widget.dataset.endpoint, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-Token': await tokenResponse.text(),
              },
              body: JSON.stringify({ message }),
              signal: controller.signal,
            });
            const payload = response.headers.get('Content-Type')?.includes('application/json') ? await response.json() : {};
            if (!response.ok || typeof payload.reply !== 'string') {
              status.textContent = payload.error || (response.status === 403
                ? 'Vuelve a iniciar sesión para usar el chat.'
                : 'El chat no respondió. Inténtalo de nuevo.');
              pending.remove();
              input.value ||= message;
              return;
            }
            const reply = addMessage(payload.reply, false);
            for (const item of Array.isArray(payload.links) ? payload.links : []) {
              if (typeof item.label === 'string' && typeof item.url === 'string') {
                const target = new URL(item.url, window.location.href);
                if (target.origin === window.location.origin) {
                  const link = document.createElement('a');
                  link.href = target.href;
                  link.textContent = item.label;
                  reply.append(link);
                }
              }
            }
            messages.scrollTop = messages.scrollHeight;
            status.textContent = '';
          }
          catch {
            pending.remove();
            input.value ||= message;
            status.textContent = 'No pudimos conectar con el chat. Inténtalo de nuevo.';
          }
          finally {
            window.clearTimeout(timer);
            sending = false;
            submit.disabled = false;
            orderQuestion.disabled = false;
          }
        });
      });
    },
  };
})(Drupal, once);

