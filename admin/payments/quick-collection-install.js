(function () {
    const button = document.getElementById('quickCollectionInstall');
    const help = document.getElementById('quickCollectionInstallHelp');
    const isAppleMobile = /iPhone|iPad|iPod/.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const isAndroid = /Android/i.test(navigator.userAgent);
    const standalone = window.matchMedia('(display-mode: standalone)');
    let installPrompt = null;
    let installed = false;

    document.getElementById('quickCollectionInstallApple').hidden = !isAppleMobile;
    document.getElementById('quickCollectionInstallAndroid').hidden = !isAndroid;

    function showHelp(show) {
        help.hidden = !show;
        button.setAttribute('aria-expanded', String(show));
    }

    function updateButton() {
        button.hidden = installed || standalone.matches || navigator.standalone === true
            || !(isAppleMobile || isAndroid || installPrompt);
        button.textContent = installPrompt ? 'Install app' : 'Add to Home Screen';
        if (button.hidden) showHelp(false);
    }

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        installPrompt = event;
        updateButton();
    });
    window.addEventListener('appinstalled', function () {
        installed = true;
        installPrompt = null;
        updateButton();
    });
    if (standalone.addEventListener) standalone.addEventListener('change', updateButton);

    button.addEventListener('click', async function () {
        if (!installPrompt) {
            showHelp(help.hidden);
            return;
        }

        const prompt = installPrompt;
        installPrompt = null;
        button.disabled = true;
        showHelp(false);
        try {
            await prompt.prompt();
            const result = await prompt.userChoice;
            if (result.outcome === 'accepted') installed = true;
        } catch (error) {
            if (isAppleMobile || isAndroid) showHelp(true);
        } finally {
            button.disabled = false;
            updateButton();
        }
    });

    updateButton();
    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('quick-collection-sw.js', {scope: './quick-collection.php'})
            .catch(function () {
                // The browser menu can still provide a shortcut.
            });
    }
}());
