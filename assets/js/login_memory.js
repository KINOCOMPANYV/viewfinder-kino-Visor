// Entrar: recuerda en este equipo el último usuario (nunca la contraseña; esa la guarda el navegador si se le permite),
// lo escribe solo y pone el cursor en la contraseña. «Mostrar contraseña» cambia el campo a texto.
(function () {
    var KEY = 'kino_last_user';
    document.querySelectorAll('form[data-remember-user]').forEach(function (form) {
        var user = form.querySelector('input[name="username"]');
        var pass = form.querySelector('input[name="password"]');
        if (!user) return;
        var saved = '';
        try { saved = localStorage.getItem(KEY) || ''; } catch (e) {}
        if (saved && !user.value) {
            user.value = saved;
            if (pass) { user.removeAttribute('autofocus'); pass.focus(); }
        }
        form.addEventListener('submit', function () {
            try { localStorage.setItem(KEY, user.value.trim()); } catch (e) {}
        });
    });
    document.querySelectorAll('input[data-show-pass]').forEach(function (box) {
        box.addEventListener('change', function () {
            var form = box.closest('form');
            var pass = form && form.querySelector('input[name="password"]');
            if (pass) pass.type = box.checked ? 'text' : 'password';
        });
    });
})();
