# 切断試験だけに使う、SFTP と Web サーバー。本物の公開先の代わりで、公開しない。
FROM alpine:3.22
RUN apk add --no-cache openssh-server apache2 \
 && adduser -D -s /sbin/nologin site && passwd -u site 2>/dev/null; mkdir -p /srv/site /run/apache2 && chown site:site /srv/site
COPY sshd_config /etc/ssh/sshd_config
COPY httpd.conf /etc/apache2/httpd.conf
CMD ["sh", "-c", "ssh-keygen -q -t ed25519 -N '' -f /etc/ssh/ssh_host_ed25519_key && httpd && exec /usr/sbin/sshd -D -e"]
