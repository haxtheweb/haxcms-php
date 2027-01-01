#!/bin/bash
# Welcome to HAXcms. Decentralize all the things.

# where am i? move to where I am. This ensures source is properly sourced
DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
cd $DIR
# move back to install root
cd ../

# Color. The vibrant and dancing melody of the sighted.
# provide messaging colors for output to console
txtbld=$(tput bold)             # BELIEVE ME. Bold.
bldgrn=$(tput setaf 2) #  WOOT. Green.
bldred=${txtbld}$(tput setaf 1) # Booooo get off the stage. Red.
txtreset=$(tput sgr0) # uhhh what?

# cave....cave....c a ve... c      a     v         e  ....
haxecho(){
  echo "${bldgrn}$1${txtreset}"
}
# EVERYTHING IS ON FIRE
haxwarn(){
  echo "${bldred}$1${txtreset}"
}
# Time to get down to brass tacks
if [ ! -d "_sites" ]; then
  mkdir _sites
fi
if [ ! -d "_config" ]; then
  mkdir _config
fi
if [ ! -d "_published" ]; then
  mkdir _published
fi
if [ ! -d "_archived" ]; then
  mkdir _archived
fi
if [ ! -d "_config/.ssh" ]; then
  mkdir _config/.ssh
fi
if [ ! -d "_config/tmp" ]; then
  mkdir _config/tmp
fi
if [ ! -d "_config/cache" ]; then
  mkdir _config/cache
fi
if [ ! -d "_config/node_modules" ]; then
  mkdir _config/node_modules
fi
if [ ! -d "_config/user" ]; then
  mkdir _config/user
fi
if [ ! -d "_config/user/files" ]; then
  mkdir _config/user/files
fi
# work on config boilerplate
if [ ! -f "_config/config.json" ]; then
  cp system/boilerplate/systemsetup/config.json _config/config.json
fi
if [ ! -f "_config/userData.json" ]; then
  cp system/boilerplate/systemsetup/userData.json _config/userData.json
fi
if [ ! -f "_config/my-custom-elements.js" ]; then
  cp system/boilerplate/systemsetup/my-custom-elements.js _config/my-custom-elements.js
fi
if [ ! -f "_config/config.php" ]; then
  cp system/boilerplate/systemsetup/config.php _config/config.php
fi
if [ ! -f "_config/.htaccess" ]; then
  cp system/boilerplate/systemsetup/.htaccess _config/.htaccess
fi
if [ ! -f "_config/user/files/.htaccess" ]; then
  cp system/boilerplate/systemsetup/.user-files-htaccess _config/user/files/.htaccess
fi
# Security (SEC-DEPLOY): archived sites must not stay publicly served
if [ ! -f "_archived/.htaccess" ]; then
  cp system/boilerplate/systemsetup/.archived-htaccess _archived/.htaccess
fi
# may need to revisit this at some point
chmod 755 _config
chmod 755 _config/tmp
chmod 755 _config/cache
chmod 755 _config/user/files
chmod 755 _sites
chmod 755 _published
chmod 755 _archived
chmod 644 _config/config.json
chmod 644 _config/userData.json

# place this in VC just so it COULD be tracked by the user
cd _sites
git init
cd ..
# whew that was hard work. the end.

# jk
# identifies this as a config directory for HAXcms since it is a generic name
touch _config/.isHAXcmsConfig
user=$1
pass=$2
email=$3
# enter a super user name, dun dun dun dunnnnnnn!
if [ -z "$user" ]; then
  read -rp "Super user name:" user
  # optional: HAX suggests it after you sign in, for when a password is forgotten
  read -rp "Super user email (optional, hit enter to skip):" email
fi
# a super, scary password prompt approaches. You roll a 31 and deal a critical security hit
if [ -z "$pass" ]; then
  read -rsp "Super user password:" pass
  echo ""
fi
# Security: secrets, salt and credentials are written by the same PHP logic
# install.php uses (password_hash, exact-assignment var_export replacement,
# random_bytes keys/salt, 0600 on config.php / SALT.txt / .pk / .rpk). The
# previous global, unescaped sed wrote the password in plaintext and a
# username or password containing / & or quotes could rewrite unrelated
# text in config.php or break it entirely.
if ! php scripts/configure-install.php --user "$user" --pass "$pass" --email "${email:-}"; then
  haxwarn "configure-install.php failed; _config/config.php was not configured"
  exit 1
fi

# place this in VC just so it COULD be tracked by the user
cd _config
git init
cd ..
# only if you use apache
if [ -z $1 ]; then
  haxecho "www-data or apache is common, hit enter to ignore"
  read -rp "Web server user:" wwwuser
fi
# only if you use apache
if [ -z $1 ]; then
  read -rp "Web server group:" wwwgrp
fi
# account for www user messaging, which is not required
if [ -z ${wwwuser} ]; then
  # I've got a bad feeling about this
  haxwarn "did nothing, make sure your web server user can write to _sites, _published, _archived"
else
  chown ${wwwuser}:${wwwgrp} _sites
  chown ${wwwuser}:${wwwgrp} _published
  chown ${wwwuser}:${wwwgrp} _archived
fi

# you get candy if you reference this
haxecho ""
haxecho "╔✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻╗"
haxecho "║                Welcome to the decentralization.               ║"
haxecho "║                                                               ║"
haxwarn "║     H  H      AAA     X   X     CCC      M   M     SSSS       ║"
haxwarn "║     H  H     A   A     X X     C   C    M M M M   S           ║"
haxwarn "║     HHHH     AAAAA      X      C        M  M  M    SSSS       ║"
haxwarn "║     H  H     A   A     X X     C   C    M     M        S      ║"
haxwarn "║     H  H     A   A    X   X     CCC     M     M    SSSS       ║"
haxecho "║                                                               ║"
haxecho "╟───────────────────────────────────────────────────────────────╢"
haxecho "║ If you have issues, submit them to                            ║"
haxwarn "║   https://github.com/haxtheweb/issues/issues                  ║"
haxecho "╟───────────────────────────────────────────────────────────────╢"
haxecho "║ ✻NOTES✻                                                       ║"
haxecho "║ All changes should be made in the _config/config.php file     ║"
haxecho "║ which has been setup during this install routine              ║"
haxecho "║                                                               ║"
haxecho "╠───────────────────────────────────────────────────────────────╣"
haxecho "║ Use  the following to get started:                            ║"
haxecho "║                                                               ║"
haxwarn "║    user name:    $user"
haxwarn "║    password:     $pass"
haxecho "║                                                               ║"
haxecho "║                        ✻ Ex  Uno Plures ✻                     ║"
haxecho "║                        ✻ From one, Many ✻                     ║"
haxecho "╚✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻✻╝"
# Community outro — mirrors the `create` CLI communityStatement so every HAX
# surface ends on the same Merlin voice (issue haxtheweb/issues#2973).
haxecho ""
haxecho "🧙  HAX @ Penn State: https://hax.psu.edu"
haxecho "🔮  Ideas to HAX Harder, Better, Faster, Stronger: https://github.com/haxtheweb/issues/issues"
haxecho "👔  Share on LinkedIn: https://bit.ly/hax-the-linkedin"
haxecho "🧵  Tweet on X: https://bit.ly/hax-the-x"
haxecho "💬  Join Community: https://discord.gg/aCGxmRHEJP"
haxecho "💡  Never. Stop. Innovating."
