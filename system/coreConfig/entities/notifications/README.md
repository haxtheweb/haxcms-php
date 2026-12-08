# Notifications: this backend's own What's New and tips

JSON files here add What's New entries and tips that only this backend can
promote (for example git-backed page revisions), merged after app-hax's
core entries and before an install's own
(`_config/entities/notifications/*.json`). Later layers replace earlier ones
by uuid. Each file may hold `types`, `releases` ([{ uuid, items }]) and
`tips`, in the same shape as app-hax's lib/whats-new files. Screenshots are
captured in webcomponents (elements/app-hax/whats-new) and named here by
`visual.file`.

haxcms-php keeps the same files in system/coreConfig/entities/notifications.
A runtime that can't do something listed here drops it with
registerNotificationAlter (src/lib/notifications.js), as haxcms-browser
does for git.
