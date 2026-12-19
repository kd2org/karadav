# KaraDAV - A lightweight WebDAV server, compatible with ownCloud and NextCloud clients

<img align="right" style="float: right" src="www/logo.svg" />

[**Donate to this project**](https://kd2.org/donate)

This is a simple and lightweight WebDAV server, allowing to easily set up a file sharing server compatible with WebDAV and NextCloud clients. It has no dependencies and good performance.

It is written in PHP (8+). The only dependency is SQLite3 for the database.

Its original purpose was to serve as a demo and test for the KD2 WebDAV library, which we developed for [Paheko](https://paheko.cloud/), our non-profit management solution, but it can also be used as a simple but powerful file sharing server.

<a href="doc/scr_files.webp"><img src="doc/scr_files.webp" alt="Web file manager" /></a> 

<a href="doc/scr_collabora.webp"><img src="doc/scr_collabora.webp" alt="Editing a file with Collabora" height=300 /></a> <a href="doc/scr_opodsync.webp"><img src="doc/scr_opodsync.webp" alt="Example of external app integration with oPodSync" height=300  /></a>

If you are looking for an even lighter WebDAV server, try also our other server, [PicoDAV](https://fossil.kd2.org/picodav/). It isn't compatible with NextCloud/ownCloud/OpenCloud clients, but it is a single file that you can drop anywhere in your document root, nothing to install!

* Fossil development repository: <https://fossil.kd2.org/karadav/>

## Features

* Good performance! More than 20 times faster than NextCloud!
* Lightweight! Less than 1MB!
* External apps (via iframe or links)
* Web UI to login, access files and apps, manage users
* Integrated web file manager (using [WebDAV Manager.js](https://fossil.kd2.org/webdav-manager/)):
	* Upload multiple files directly from browser, using paste or drag and drop
	* Rename, delete, copy, move
	* Create and edit text files (code editor)
	* Create directories
	* MarkDown live preview
	* Preview of images, text, MarkDown and PDF
	* Editing of Office files using Collabora or OnlyOffice
	* Download/delete selected files from a directory
  * Download selected files as a ZIP file
  * Thumbnails
  * File sharing
* Support for listing and downloading files for legacy/limited/text browsers (without Javascript, or a JS stack that is too old: old Androids, Lynx, Dillo, NetSurf, etc. even curl): always have access to your files!
* WebDAV class 1, 2, 3 support, support for Etags
* No database server is required (SQLite is used)
* Multiple user accounts
* Support for per-user quota
* Share files using WebDAV: delete, create, update, mkdir, get, list
* Compatible with WebDAV clients
* Support for HTTP ranges (partial download of files)
* Support for [RFC 3230](https://greenbytes.de/tech/webdav/rfc3230.xhtml) to get the MD5 digest hash of a file (to check integrity) on `HEAD` requests (only MD5 is supported so far)
* Support for setting the file modification time using `PROPPATCH` and `Win32LastModifiedTime` or `{DAV:}lastmodified` properties
* Support for `Content-MD5` with `PUT` requests, see [dCache documentation for details](https://dcache.org/old/manuals/UserGuide-6.0/webdav.shtml#checksums)
* Support for some of the [Microsoft proprietary properties](https://greenbytes.de/tech/webdav/webdavfaq.html)
* Passes most of the [Litmus compliance tests](https://github.com/tolsen/litmus) (see below)
* Supports WOPI, for editing and viewing of documents using OnlyOffice, Collabora Online or MS Office.
* Support for LDAP
* Trashbin: files are moved to a `.trash` folder before being deleted completely
* Support for 32-bits platforms (eg. Raspberry Pi)

### NextCloud/ownCloud/OpenCloud features

KaraDAV is compatible with ownCloud, OpenCloud and NextCloud clients, because on Android there is not much nice WebDAV clients, and on desktop their clients allow for two-way sync, which no other WebDAV client provides.

The following specific (not part of WebDAV) features are supported:

* [File sharing](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/OCS/ocs-share-api.html)
* [NextCloud Notes](https://github.com/nextcloud/notes) [API](https://github.com/nextcloud/notes/blob/main/docs/api/v1.md) (v1.3 only)
* [Direct download](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/OCS/ocs-api-overview.html#direct-download)
* [Chunk upload](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/WebDAV/chunking.html)
* [Trashbin](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/WebDAV/trashbin.html)
* `X-OC-MTime` [header](https://gitlab.gnome.org/GNOME/gvfs/-/issues/637) to set file modification time (also supported by [rclone](https://rclone.org/webdav/#provider-notes))
* `OC-Checksum` [header](https://github.com/owncloud-archive/documentation/issues/2964) to verify file upload integrity
* Login via app-specific passwords (necessary for NextCloud desktop and Android clients)
* Thumbnail/preview of images
* Workspace notes (`README.md` displayed on top of directory listing on Android app) and workspace notes editing

KaraDAV is not a drop-in replacement for NextCloud. It is not intended to be. It is just focused on files.

### Comparison with NextCloud/ownCloud

| Feature | KaraDAV | NextCloud | OCIS/OpenCloud |
| -: | :- | :- |  :- | 
| License | AGPL | AGPL | AGPL |
| Language | PHP (no framework) | PHP | Go |
| Ease of setup | Easy | Easy | Very complex |
| Speed | Fast | Sloooow | Average? |
| Package size | < 0.5 MB | > 800 MB | ~200 MB |
| Lines of code | ~7500 lines | ~2,200,000 lines | ~3,150,000 lines |
| WebDAV library | KD2 | SabreDAV | gowebdav/Radicale |
| WebDAV compliance | 3/5 | 4/5 | 4/5 |
| Linux clients | ✅ | ✅ | ✅ |
| Windows clients | ✅ | ✅ | ✅ |
| Mac clients | ✅ | ✅ | ✅ |
| Android clients | ✅ | ✅ | ✅
| iOS clients | Untested | ✅ | ✅ |
| Trashbin | ✅ | ✅ | ✅ |
| Chunked upload of large files | ✅ | ✅ | ✅ |
| Notes | ✅ | ✅ | ✅ |
| File versioning | Planned | ✅ | ✅ |
| File sharing | ✅ | ✅ | ✅ |
| File searching | Planned | ✅ | ✅ |
| Calendar | ❌ | ✅ | ✅ |
| Contacts | ❌ |  ✅ | ✅ |
| Install other apps | ✅¹ | ✅ | ✅ |
| 2FA | Planned |  ✅ | ✅ |
| LDAP | ✅ | ✅ | ✅ |
| Database | SQLite | SQLite, PostgreSQL, MySQL | Filesystem |
| Web UI | Minimal | Advanced, but clunky | Basic |
| Commercial support | ❌ |  ✅ | ✅ |

1. See [documentation on external apps](doc/APPS.md)

# Clients compatibility

## NextCloud/ownCloud clients

This server should be compatible with ownCloud and NextCloud synchronization clients (desktop, mobile, CLI).

**We recommend the ownCloud or OpenCloud apps**, as they are more stable and lighter :)

Note that even though it has been tested with NC/OC clients, KaraDAV might stop working at any time with these clients if their publishers decide so.

### Desktop

| Client | Type | Working? | Notes |
| -: | :-: | :-: | :- |
| [ownCloud](https://owncloud.com/desktop-app/) | Files sync | ✅ | **Recommended** |
| [ownCloud CLI](https://doc.owncloud.com/desktop/next/advanced_usage/command_line_client.html) | Files sync | ✅ | |
| [NextCloud](https://nextcloud.com/install/) | Files sync | ✅ | |
| [NextCloud CLI](https://docs.nextcloud.com/desktop/3.5/advancedusage.html) | Files sync | ✅ | *make sure to pass options before parameters* |
| [OpenCloud](hhttps://opencloud.eu/) | Files sync | ? | Untested. Should work (ownCloud fork). |
| [Iotas](https://gitlab.gnome.org/World/iotas) (GNOME App) | Notes | ✅ | Available in Debian stable (Trixie) |
| qOwnNotes | Notes | ❌ | No support for NextCloud Notes API, requires a [custom PHP app on the server](https://apps.nextcloud.com/apps/qownnotesapi) |

### Android

| Client | Type | Working? | Notes |
| -: | :-: | :-: | :- |
| [ownCloud](https://f-droid.org/en/packages/com.owncloud.android/) | Files sync | ✅ | **Recommended** |
| [OpenCloud](https://f-droid.org/en/packages/eu.opencloud.android/) | Files sync | ✅ | **Recommended** (ownCloud fork) |
| [NextCloud](https://f-droid.org/en/packages/com.nextcloud.client/) | Files sync | ✅ | Will consume a lot of battery on some phones |
| [NextCloud Notes](https://f-droid.org/en/packages/com.nextcloud.client/) | Notes | ✅ | Requires the NextCloud Android app |
| [MyOwnNotes](https://f-droid.org/en/packages/com.owncloud.android/) | Notes | ✅ | Requires the ownCloud Android app |
| [Quillpad](https://f-droid.org/packages/io.github.quillpad/) | Notes | ✅ | |
| [LesPas](https://f-droid.org/packages/site.leos.apps.lespas/) | Photo gallery | ✅ |  |
| [Yaga](https://vauvenal5.github.io/yaga-docs/sync_flow/) | Photo gallery | ? | Not sure how this app is supposed to work? |
| [Memories Android](https://f-droid.org/en/packages/gallery.memories/) | Photo gallery | ❌ | Requires a [custom PHP app on the server](https://apps.nextcloud.com/apps/memories) |

### iOS

The NextCloud and ownCloud iOS clients have issues. They are currently blocked in KaraDAV, to make sure they can't delete any data by error.

I don't own an Apple device. If someone with an Apple device wants to do some testing and suggest a patch, please change `BLOCK_IOS_APPS` to `false` in `config.local.php` (see configuration doc).

## WebDAV clients compatibility

### Recommended (tested with KaraDAV)

* Linux:
  * KDE-based file browsers: Dolphin, Konqueror, Krusader…
  * GTK-based file browsers (Thunar, Nautilus, Caja, PCManFM, etc.): they will work, but the GTK implementation is usually slower than KDE
  * [FUSE webdavfs](https://github.com/miquels/webdavfs)
* MacOS:
  * [Cyberduck](https://cyberduck.io/) or [Mountain Duck](https://mountainduck.io/) (proprietary)
* Windows:
  * [Cyberduck](https://cyberduck.io/) or [Mountain Duck](https://mountainduck.io/) (proprietary)
  * [WinSCP](https://winscp.net/)
* Android:
* [Mirror](https://github.com/He11PC/android-mirror): two-way sync between WebDAV and local folders, works well, and has a NO AI policy <3
  * [DAVx⁵](https://www.davx5.com/) (libre), see [the manual](https://manual.davx5.com/webdav_mounts.html) for how to set up a WebDAV mount
  * [RCX](https://f-droid.org/en/packages/io.github.x0b.rcx/) or its fork [Round-Sync](https://github.com/newhinton/Round-Sync)
  * [Voyager](https://github.com/AlanHuang99/Voyager) (made with AI?) file manager
  * [Twig](https://github.com/dev2ex/twig) (made with AI?) dual pane file manager, seems like it is a copy of X-Plore

### Others

* [rclone](https://rclone.org/webdav/) works, including [bi-directional sync](https://rclone.org/bisync/)! Pick `NextCloud` as the WebDAV vendor to enable advanced sync features.
* Linux:
  * davfs2 is **NOT** recommended: it is very slow, and it is using a local cache, meaning changing a file locally may not be synced to the server for a few minutes, leading to things getting out of sync. If you have to use it, at least disable locks, by setting `use_locks=0` in the config. Other recommended options are `gui_optimize=1` and `delay_upload=0`. See manpage for details.
  * [csync](https://csync.org/) on Linux (works). This is a library offering two-way sync, it is used by the ownCloud client, but it has a command-line client. Just replace `http` with `owncloud`, and `https` with `ownclouds` in URL, eg. `csync /home/username/sync ownclouds://karadav.example/files/username/`
  * [cadaver](https://notroj.github.io/cadaver/) command-line client for WebDAV (untested)
  * [Celeste](https://github.com/hwittenborn/celeste) is a Rclone GUI to sync your directories (untested)
  * [Filestash](https://github.com/mickael-kerjean/filestash) is a web client (untested)
* Windows:
  * the native webclient (also called 'MiniRedir') **is notoriously bad**. We tested it successfully on Windows 10, but it seems to now [be deprecated and scheduled to be removed](https://help.nextcloud.com/t/end-of-microsoft-support-for-its-webclient-service-on-windows-10-and-11/174121) in Windows 11.
  * [CarotDAV](http://rei.to/carotdav_en.html) (proprietary, untested)
* Android:
  * [EasySync](https://github.com/phpbg/easysync) (tested, but does not allow to sync user-chosen folders)
  * [Voyager](https://github.com/AlanHuang99/Voyager) (made with AI?) file manager, tested to work
  * [WebDAV provider](https://github.com/alexbakker/webdav-provider) (gives access to WebDAV from other file managers, like DAVx5 does, untested)
  * [WebDAV Sync](https://github.com/SakiiCode/WebDavSync) (untested)
  * [X-Plore](https://www.lonelycatgames.com/apps/xplore) (proprietary) has been tested and works, but the app is now full of intrusive video ads, don't use it!
  * [DrivinCloudOpen](https://github.com/bohwaz/drivinCloudOpen) is a defunct open-source Android WebDAV client that was easy to use
* iOS: untested, you will find WebDAV clients in the app store

## WOPI (office document editing) server compatibility

KaraDAV has been tested successfully with:

* Collabora Development Edition (see [COLLABORA.md](doc/COLLABORA.md))
* OnlyOffice Community Edition

## Future development

See [the roadmap](doc/ROADMAP.md).

## Install instructions

See [specific install documentation](doc/INSTALL.md).

## Dependencies

This depends on the KD2\WebDAV and KD2\WebDAV_NextCloud classes from the [KD2FW package](https://fossil.kd2.org/kd2fw/), which are packaged in this repository.

They are lightweight and easy to use in your own software to add support for WebDAV and NextCloud clients to your software. Contact us for a commercial license.

## Similar software alternatives

* [dav-next](https://codeberg.org/lunae/dav-next): a nginx module with support for Android app login flow and chunked uploads, currently the closest to KaraDAV
* [Davros](https://github.com/mnutt/davros/) used to be compatible with NextCloud client [before version 2.5.0](https://github.com/owncloud/client/issues/6775)
* [FileRun](https://filerun.com/) is a proprietary solution compatible with the NextCloud Android app
* [webdav](https://github.com/faust93/webdav): a Go WebDAV server that supports NextCloud thumbnail API

These don't support NextCloud or ownCloud clients:

* Apache mod_dav is fast and easy to set up.
* [SFTPGo](https://sftpgo.com/)
* [Pydio Cells](https://pydio.com/)
* [Seafile](https://manual.seafile.com/12.0/extension/webdav/)
* [BewCloud](https://github.com/bewcloud/bewcloud) ([doesn't support all of WebDAV currently](https://github.com/bewcloud/bewcloud/issues/32))
* [OxiCloud](https://github.com/DioCrafts/OxiCloud) (work in progress)

## Performance

I created 300 small random files, totalling 5.5 MB:

```
for n in {1..300}; do
    dd if=/dev/urandom of=file$( printf %03d "$n" ).bin bs=1 count=$(( RANDOM + 1024 ))
done
```

Then I timed KaraDAV, mod_dav and NextCloud (24) (all installed on my laptop, with Apache 2.4) with various WebDAV clients doing those tasks:

* Copy 300 small files to the WebDAV share
* Refresh the directory (press F5)
* Delete all 300 selected files

KaraDAV performance was very close to mod_dav, and NextCloud performance was incredibly poor.

| Client | KaraDAV | NextCloud | mod_dav |
| --- | --- | --- | --- |
| Dolphin (KDE) | 5 seconds | 1 minute 15 seconds | 3 seconds |
| Thunar (GTK) | 5 seconds | 1 minute 50 seconds | 5 seconds |
| WebDAV Manager.js | 4 seconds (no delete) | -- | -- |

At the time of this test, WebDAV Manager.js didn't have the ability to select and delete multiple files at once, so the time shown is only for copy and refresh.

## Litmus compliance tests

Tests were performed using litmus source code as of December 13, 2017 from [the Github repo](https://github.com/tolsen/litmus).

We are not aiming at 100% pass, as we are mainly targeting file sharing, so we are not currently trying to fix rare `PROPPATCH` issues, but pull requests are welcome.

```
-> running `http':
 0. init.................. pass
 1. begin................. pass
 2. expect100............. pass
 3. finish................ pass
<- summary for `http': of 4 tests run: 4 passed, 0 failed. 100.0%

-> running `basic':
 0. init.................. pass
 1. begin................. pass
 2. options............... pass
 3. put_get............... pass
 4. put_get_utf8_segment.. pass
 5. mkcol_over_plain...... pass
 6. delete................ pass
 7. delete_null........... pass
 8. delete_fragment....... pass
 9. mkcol................. pass
10. mkcol_percent_encoded. pass
11. mkcol_again........... pass
12. delete_coll........... pass
13. mkcol_no_parent....... pass
14. mkcol_with_body....... pass
15. mkcol_forbidden....... pass
16. chk_ETag.............. pass
17. finish................ pass
<- summary for `basic': of 18 tests run: 18 passed, 0 failed. 100.0%

-> running `copymove':
 0. init.................. pass
 1. begin................. pass
 2. copy_init............. pass
 3. copy_simple........... pass
 4. copy_overwrite........ pass
 5. copy_nodestcoll....... pass
 6. copy_cleanup.......... pass
 7. copy_content_check.... pass
 8. copy_coll_depth....... pass
 9. copy_coll............. pass
10. depth_zero_copy....... pass
11. copy_med_on_coll...... pass
12. move.................. pass
13. move_coll............. pass
14. move_cleanup.......... pass
15. move_content_check.... pass
16. move_collection_check. pass
17. finish................ pass
<- summary for `copymove': of 18 tests run: 18 passed, 0 failed. 100.0%

```

With this litmus version, `props` and `locks` tests currently fail.

But they mostly pass with litmus 0.13-3 supplied by Debian:

```
-> running `props':
 0. init.................. pass
 1. begin................. pass
 2. propfind_invalid...... pass
 3. propfind_invalid2..... pass
 4. propfind_d0........... pass
 5. propinit.............. pass
 6. propset............... pass
 7. propget............... pass
 8. propextended.......... pass
 9. propmove.............. pass
10. propget............... pass
11. propdeletes........... pass
12. propget............... pass
13. propreplace........... pass
14. propget............... pass
15. propnullns............ pass
16. propget............... pass
17. prophighunicode....... pass
18. propget............... pass
19. propremoveset......... pass
20. propget............... pass
21. propsetremove......... pass
22. propget............... pass
23. propvalnspace......... pass
24. propwformed........... pass
25. propinit.............. pass
26. propmanyns............ pass
27. propget............... pass
28. propcleanup........... pass
29. finish................ pass
<- summary for `props': of 30 tests run: 30 passed, 0 failed. 100.0%

-> running `locks':
 0. init.................. pass
 1. begin................. pass
 2. options............... pass
 3. precond............... pass
 4. init_locks............ pass
 5. put................... pass
 6. lock_excl............. pass
 7. discover.............. pass
 8. refresh............... pass
 9. notowner_modify....... pass
10. notowner_lock......... pass
11. owner_modify.......... pass
12. notowner_modify....... pass
13. notowner_lock......... pass
14. copy.................. pass
15. cond_put.............. pass
16. fail_cond_put......... pass
17. cond_put_with_not..... pass
18. cond_put_corrupt_token WARNING: PUT failed with 400 not 423
    ...................... pass (with 1 warning)
19. complex_cond_put...... pass
20. fail_complex_cond_put. pass
21. unlock................ pass
22. fail_cond_put_unlocked pass
23. lock_shared........... pass
24. notowner_modify....... pass
25. notowner_lock......... FAIL (LOCK on locked resource)
26. owner_modify.......... pass
27. double_sharedlock..... FAIL (shared LOCK on locked resource:
423 Locked)
28. notowner_modify....... pass
29. notowner_lock......... pass
30. unlock................ pass
31. prep_collection....... pass
32. lock_collection....... pass
33. owner_modify.......... FAIL (PROPPATCH on locked resource on `/files/demo/litmus/lockcoll/lockme.txt': 423 Locked)
34. notowner_modify....... pass
35. refresh............... pass
36. indirect_refresh...... pass
37. unlock................ pass
38. unmapped_lock......... WARNING: LOCK on unmapped url returned 200 not 201 (RFC4918:S7.3)
    ...................... pass (with 1 warning)
39. unlock................ pass
40. finish................ pass
<- summary for `locks': of 41 tests run: 38 passed, 3 failed. 92.7%
-> 2 warnings were issued.
```

## Contributions

* Contributions (bug reports, patches) are welcome as long as they are well-intended.
* Keep in mind that this project is maintained on my own free time, I have no obligation to maintain it, and I have no obligation to reply quickly. I may be off hiking in the woods, are doing other interesting things that don't involve a screen.
* New features and large patches must be discussed with the developers beforehand, or they might not get integrated (as they require a lot of work to read, understand, and merge).
* Use of AI is highly discouraged (as it destroys the planet!), but:
  * Use of AI to identify bugs and sources of bugs is fine.
  * AI-generated code may be provided as a suggestion, but will never be integrated in the codebase.
  * Use of AI to generate PRs or issues is forbidden. I want to talk with humans, not machines, thanks.

## Author

* [BohwaZ](https://mamot.fr/@bohwaz)
* This project is provided by a non-profit organization, [**you can donate to help us maintain it**](https://kd2.org/donate).
* Icons: [Tabler](https://github.com/tabler/tabler-icons)

### Contributors

Thank you:

* Cédric Picard, for the security report
* Everyone who have contributed bug reports, ideas or small PRs!

## License

This software and its dependencies are available as anti-capitalist software under the GNU AGPL v3 license.

Text and data mining and AI training using contents of this software and dependencies are strictly forbidden, pursuant to Article 4(3) of Directive (EU) 2019/790. `<TDM-Reservation: 1>`
