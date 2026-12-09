# Remote file hosts

FLEXIcontent can store a file as a URL instead of an upload. When the server itself has to request such a URL (to read the file size, or to pass the download through the site), it only does so for public HTTP(S) hosts on the standard ports. Two options widen that rule.

They are in **Components → FLEXIcontent → Configuration → Files → Limits**, under **Remote files (URLs)**.

![The remote file options in the Files tab of the FLEXIcontent configuration](images/remote-file-hosts-options.png)

## Host name of this site

URL files on this host may use the standard HTTP and HTTPS ports even on a private network. For a different port, add the exact hostname and port to **Trusted remote file hosts**, for example `intranet.example:8080`. This also applies when `live_site` includes that port.

- If `live_site` is set in `configuration.php`, the host of that URL is used and this option is ignored.
- Otherwise this option is used. While it is empty, it is filled in with the host name that a configuration administrator uses when opening the FLEXIcontent dashboard.
- Change it if the site is reached under another name. Enter one host name, without `https://`.

The host name of a visitor's request is never used for this. A visitor can send any host name, so the value has to come from the configuration.

## Trusted remote file hosts

List trusted services one per line.

- `files.example.com` allows an external file server on every port. For the site's own hostname, list each additional port explicitly.
- `files.example.com:8443` allows only that port.
- A listed host may use a private network address.

When this list has entries, downloads are passed through the site only for the listed hosts and the site's own host. Other URL files still work: the visitor's browser is sent to the URL directly.
