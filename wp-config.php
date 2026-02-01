<?php
define( 'WP_CACHE', true );
/**
 * The base configuration for WordPress
 *
 * The wp-config.php creation script uses this file during the installation.
 * You don't have to use the web site, you can copy this file to "wp-config.php"
 * and fill in the values.
 *
 * This file contains the following configurations:
 *
 * * Database settings
 * * Secret keys
 * * Database table prefix
 * * Localized language
 * * ABSPATH
 *
 * @link https://wordpress.org/support/article/editing-wp-config-php/
 *
 * @package WordPress
 */

// ** Database settings - You can get this info from your web host ** //
/** The name of the database for WordPress */
define( 'DB_NAME', 'local' );

/** Database username */
define( 'DB_USER', 'root' );

/** Database password */
define( 'DB_PASSWORD', 'root' );

/** Database hostname */
define( 'DB_HOST', 'localhost' );

/** Database charset to use in creating database tables. */
define( 'DB_CHARSET', 'utf8' );

/** The database collate type. Don't change this if in doubt. */
define( 'DB_COLLATE', '' );

/**#@+
 * Authentication unique keys and salts.
 *
 * Change these to different unique phrases! You can generate these using
 * the {@link https://api.wordpress.org/secret-key/1.1/salt/ WordPress.org secret-key service}.
 *
 * You can change these at any point in time to invalidate all existing cookies.
 * This will force all users to have to log in again.
 *
 * @since 2.6.0
 */
define( 'AUTH_KEY',          'Z5Z=WD1WK.zU1-W^6$Wk?Z|0go2K>*APgqc:Hi;dN>0AX ga*%#x)rZgWrZ)E/r0' );
define( 'SECURE_AUTH_KEY',   '%eY|D4;a3ff4SCY)kbz|aI(HSO@,@qR}Qm T`Y&,&JgyCx<l/hi(X<,a-xfS).1E' );
define( 'LOGGED_IN_KEY',     '*N,`ZJCq&v_hTT/|1t#`w{I)zxTQ8<;s^kw)tdJanE!VZ;X#ZLOO/_>JYfd[saz4' );
define( 'NONCE_KEY',         '~4ZV.Y(ps|b`9G4Cs{h8n1wyK+3gUUKDE!:o6Btyf{5T_Kb8xK<m=~s{bQ &2|*|' );
define( 'AUTH_SALT',         '}fSWhi0f/`Z2}V9201#a}AslK#3;#rz&f%v>T!2ilHjoc@2cZ7WC~qvK]_SsTbsm' );
define( 'SECURE_AUTH_SALT',  'q~!ks),fv!(4!v/bQ`=}W lA9t)tR)(YQ[9kKO>+<?9+u<_fYu6u%A#{#I~*?:.s' );
define( 'LOGGED_IN_SALT',    'l6(#bS3(13FI+m$]pm`AD*P,1)iBus#lE.4q) <:wiHf@;Z)&2AS_UTE`)E8WJJC' );
define( 'NONCE_SALT',        '=X@kWVDZ1s}lAdyEKq/`aKJ4/ 2z|qO6_Fnz_>#TpY;s&k>{#M?%!uz5/YJJM>}2' );
define( 'WP_CACHE_KEY_SALT', '~BC#(CMw[G& tY6>aXCn|=N]z;!41cO&7-NPfk0;6}i~Zd4{nUV/-2fZMGkGG^8=' );

define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', true);
@ini_set('display_errors', 0);




/**#@-*/

/**
 * WordPress database table prefix.
 *
 * You can have multiple installations in one database if you give each
 * a unique prefix. Only numbers, letters, and underscores please!
 */
$table_prefix = 'wp_';


/* Add any custom values between this line and the "stop editing" line. */



/**
 * For developers: WordPress debugging mode.
 *
 * Change this to true to enable the display of notices during development.
 * It is strongly recommended that plugin and theme developers use WP_DEBUG
 * in their development environments.
 *
 * For information on other constants that can be used for debugging,
 * visit the documentation.
 *
 * @link https://wordpress.org/support/article/debugging-in-wordpress/
 */
if ( ! defined( 'WP_DEBUG' ) ) {
	define( 'WP_DEBUG', false );
}

define( 'WP_ENVIRONMENT_TYPE', 'local' );
/* That's all, stop editing! Happy publishing. */

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/** Sets up WordPress vars and included files. */
require_once ABSPATH . 'wp-settings.php';
