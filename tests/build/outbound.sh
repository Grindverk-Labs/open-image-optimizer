#!/usr/bin/env bash
#
# Lists calls in the plugin's code that could reach another server. The only
# one allowed is the Site Health loopback probe in ExposureProbe::local_get(),
# which requests this site's own originals folder. Exits 1 when it finds any other.

cd "$(dirname "$0")/../.." || exit 2

php='wp_remote_|wp_safe_remote_|WP_Http|Requests::|WpOrg\\Requests|curl_|fsockopen|pfsockopen|socket_create|socket_connect|stream_socket_client|download_url\(|wp_oembed_get|fetch_feed|dns_get_record|gethostbyname|(file_get_contents|fopen|readfile)\( *['"'"'"]https?:'
# Requests in scripts go to the site's REST API or the plugin's own files;
# flag any with a literal address, direct external apiFetch url, XHR, and sockets.
js='(fetch|sendBeacon|importScripts|new EventSource)\( *['"'"'"`]https?:|new (WebSocket|SharedWorker)|XMLHttpRequest'
# Webpack minifies apiFetch identifiers, so also catch literal external url properties
# in built bundles, and scan non-worker bundles for XMLHttpRequest (optimize-worker.js
# includes dead Emscripten readAsync XHR fallbacks from @jsquash/* that are never called).
built='(fetch|sendBeacon|importScripts)\(["'"'"'`]https?:|new (WebSocket|EventSource|SharedWorker)\(|\burl:["'"'"'`]https?:'

# Helpers that read a response or build a URL send nothing.
helpers='wp_remote_retrieve_[a-z_]+|WP_Http::make_absolute_url'
# The probe: the one request in ExposureProbe::local_get().
probe='^includes/Originals/ExposureProbe\.php:[0-9]+:[[:space:]]*\$response = wp_remote_get\($'

calls=$(
	grep -rnE "$php" includes open-image-optimizer.php uninstall.php |
		sed -E "s/$helpers//g" | grep -E "$php"
)
probes=$(printf '%s\n' "$calls" | grep -cE "$probe")
found=$(
	{
		printf '%s\n' "$calls" | grep -vE "$probe"
		grep -rnE "$js" src
		find src -type f -name '*.js' -print0 | xargs -0 perl -0777 -ne 'while (/apiFetch\s*\(\s*(\{(?:[^{}]|(?1))*\})/gs) { my $obj = $1; print "$ARGV: apiFetch url\n" if $obj =~ /\burl\s*:(?!\s*['"'"'"`]\/(?!\/))/; }'
		if [ -d build ]; then
			grep -rnE "$built" build --include='*.js'
			grep -rnE 'XMLHttpRequest' build --include='*.js' --exclude='optimize-worker.js'
		fi
	} | grep -v '^$'
)
if [ "$probes" -ne 1 ]; then
	echo "Expected one loopback request in ExposureProbe::local_get(), found $probes."
	exit 1
fi
if [ -n "$found" ]; then
	printf '%s\n' "$found"
	exit 1
fi
