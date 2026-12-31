// kipApp sends its token in the x-auth header of its own API calls. Keep the latest one, in memory only.
chrome.webRequest.onBeforeSendHeaders.addListener(
    ({ requestHeaders }) => {
        const token = requestHeaders?.find((h) => h.name.toLowerCase() === 'x-auth')?.value?.replace(/^Bearer\s+/i, '');
        if (token?.split('.').length === 3) chrome.storage.session.set({ token });
    },
    { urls: ['https://kipapp.bps.go.id/api/*'] },
    ['requestHeaders'],
);
