telegram bot to manage servers (inside the bot)

- VLESS (Reality OR Websocket)
- NaiveProxy
- OpenConnect
- Wireguard
- Amnezia
- AdguardHome
- MTProto
- PAC
- automatic ssl
- logs: все контейнеры пишут в stdout/stderr -> Vector -> Loki -> раздел logs в телеграме (своя web-страница: выбор сервиса, автоподгрузка при скролле)

---
environment: ubuntu 22.04/24.04, debian 11/12

## Install:

```shell
wget -O- https://raw.githubusercontent.com/mercurykd/vpnbot/master/scripts/init.sh | sh -s YOUR_TELEGRAM_BOT_KEY master
```
#### Restart:
```shell
make r
```
#### autoload:
```shell
crontab -e
```
add `@reboot cd /root/vpnbot && make r` and save

#### Backup / restore:
```shell
make backup                          # save settings to ./backup.json
make restore                         # restore from ./backup.json
make restore FILE=/root/backup.json  # restore from another file
make restore-check FILE=backup.json  # validate the file, change nothing
```
after restoring on a clean server run `make r` if some services keep old configs

