#!/usr/bin/env bash
#
# Lists calls in the plugin's code that could reach another server. The only
# one allowed is the Site Health loopback probe in BackupStore, which
# requests this site's own backup directory. Exits 1 when it finds any other.

cd "$(dirname "$0")/../.." || exit 2

php='wp_remote_|wp_safe_remote_|WP_Http|Requests::|curl_|fsockopen|stream_socket_client|download_url\(|file_get_contents\( *['"'"'"]https?:'
# Requests in scripts go to the site's REST API or the plugin's own files;
# flag any with a literal address, and sockets.
js='(fetch|sendBeacon|importScripts|new EventSource)\( *['"'"'"`]https?:|new WebSocket'

found=$(
	{
		grep -rnE "$php" includes open-optimizer.php uninstall.php |
			grep -v '^includes/Backup/BackupStore.php:'
		grep -rnE "$js" src
	}
)
if [ -n "$found" ]; then
	printf '%s\n' "$found"
	exit 1
fi
