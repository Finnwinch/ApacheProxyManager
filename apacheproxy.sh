#!/bin/bash

CONF_FILE="path du fichier .conf"
MAIN_DOMAIN="le nom de domaine"
DIALOG=${DIALOG=dialog}
EDITOR=${EDITOR:-vim}

[ ! -f "$CONF_FILE" ] && { echo "Fichier $CONF_FILE introuvable"; exit 1; }

list_domains() {
    grep -E "ServerName" "$CONF_FILE" | sed 's/^#\s*//' | awk '{print $2}'
}

is_disabled() {
    local domain="$1"
    grep -E "^[[:space:]]*#.*ServerName[[:space:]]+$domain" "$CONF_FILE" >/dev/null
}

enable_domain() {
    local domain="$1"
    sed -i "/ServerName[[:space:]]\+$domain/,/<\/VirtualHost>/ s/^#//" "$CONF_FILE"
}

disable_domain() {
    local domain="$1"
    sed -i "/ServerName[[:space:]]\+$domain/,/<\/VirtualHost>/ s/^/#/" "$CONF_FILE"
}

add_domain() {
    local subdomain full_domain port

    subdomain=$(dialog --stdout --inputbox "Nom du sous-domaine (ex: test)" 8 50)
    [ -z "$subdomain" ] && return

    if [[ "$subdomain" == *.* ]]; then
        full_domain="$subdomain"
    else
        full_domain="$subdomain.$MAIN_DOMAIN"
    fi

    port=$(dialog --stdout --inputbox "Port local associé (ex: 9992)" 8 50)
    [ -z "$port" ] && return

    cat >> "$CONF_FILE" <<EOF

<VirtualHost *:80 *:443>
    ServerName $full_domain

    RewriteEngine On
    RewriteCond %{HTTPS} !=on
    RewriteRule ^/?(.*) https://%{SERVER_NAME}/\$1 [R=301,L]

    SSLEngine on
    SSLCertificateFile /etc/ssl/cert.pem
    SSLCertificateKeyFile /etc/ssl/key.pem

    ProxyPreserveHost On
    ProxyPass / http://localhost:$port/
    ProxyPassReverse / http://localhost:$port/
</VirtualHost>
EOF

    dialog --msgbox "✅ Sous-domaine ajouté : $full_domain → port $port" 7 60
}

delete_domain() {
    local domain
    local options=()
    for d in $(list_domains); do
        options+=("$d" "")
    done

    domain=$(dialog --stdout --menu "Choisir un sous-domaine à supprimer :" 20 70 10 "${options[@]}")
    [ -z "$domain" ] && return

    sed -i -E "/<VirtualHost[^\>]*>/,/<\/VirtualHost>/{
        /ServerName[[:space:]]+$domain/{
            :a
            N
            /<\/VirtualHost>/!ba
            d
        }
    }" "$CONF_FILE"

    sed -i '/^[[:space:]]*$/N;/^\n$/D' "$CONF_FILE"

    dialog --msgbox "❌ Sous-domaine supprimé : $domain" 6 50
}

edit_config() {
    clear
    echo "💡 Appuie sur :wq pour sauvegarder et quitter."
    echo "Éditeur utilisé : $EDITOR"
    sleep 1
    $EDITOR "$CONF_FILE"

    dialog --yesno "Souhaitez-vous recharger Apache après modification ?" 7 60
    if [ $? -eq 0 ]; then
        systemctl reload apache2 && dialog --msgbox "🔁 Apache rechargé." 6 40
    fi
}

toggle_domain() {
    local options=()
    local domain

    for domain in $(list_domains); do
        if is_disabled "$domain"; then
            options+=("$domain" "❌ désactivé")
        else
            options+=("$domain" "✅ actif")
        fi
    done

    domain=$(dialog --clear --stdout --title "Gestion des sous-domaines" \
        --menu "Sélectionne un sous-domaine pour activer/désactiver :" 20 70 10 "${options[@]}")

    [ -z "$domain" ] && return

    if is_disabled "$domain"; then
        enable_domain "$domain"
        dialog --msgbox "✅ $domain a été activé." 6 50
    else
        disable_domain "$domain"
        dialog --msgbox "❌ $domain a été désactivé." 6 50
    fi
}

main_menu() {
    while true; do
        CHOICE=$(dialog --clear --stdout --title "(CLI) Reverse Proxy Manager ($MAIN_DOMAIN)" \
            --menu "Choisis une action :" 20 70 10 \
            1 "Lister / Activer / Désactiver un sous-domaine" \
            2 "Ajouter un sous-domaine" \
            3 "Supprimer un sous-domaine" \
            4 "Modifier le fichier $CONF_FILE" \
            5 "Recharger Apache" \
            6 "Quitter")

        case $CHOICE in
            1) toggle_domain ;;
            2) add_domain ;;
            3) delete_domain ;;
            4) edit_config ;;
            5) systemctl restart apache2 && dialog --msgbox "🔁 Apache rechargé." 6 40 ;;
            6) clear; exit 0 ;;
        esac
    done
}

main_menu

