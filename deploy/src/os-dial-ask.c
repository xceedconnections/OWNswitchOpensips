/*
 * Native OpenSIPS dial helper client → ownswitch diald (unix socket).
 * Avoids bash+nc fork tax on every INVITE/GATE/CLI.
 * Falls back to PHP CLI scripts when diald is down.
 *
 * Build: gcc -O2 -Wall -o os-dial-ask os-dial-ask.c
 * Install: /usr/local/sbin/os-dial-ask
 *
 * Protocol (one line in / one line out):
 *   request:  INVITE|GATE|PROFILE|IPRESOLVE|SIPLIM|CIDPICK|CLI|PING ...
 *   response: OK <payload>   or   ERR <payload>
 *
 * Exit codes match legacy bash client:
 *   OK  → 0 (print payload)
 *   ERR → 1 for INVITE/SIPLIM/CLI; 0 for GATE/PROFILE/IPRESOLVE/CIDPICK/PING (OpenSIPS reads body)
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <poll.h>

#ifndef SOCK_DEFAULT
#define SOCK_DEFAULT "/run/ownswitch/diald.sock"
#endif

#define REQ_MAX 2048
#define RESP_MAX 4096

static void upper_cmd(char *s)
{
    for (; *s; s++) {
        if (*s >= 'a' && *s <= 'z') {
            *s = (char)(*s - 'a' + 'A');
        } else {
            break;
        }
    }
}

static int soft_err_cmd(const char *cmd)
{
    return strcmp(cmd, "GATE") == 0
        || strcmp(cmd, "PROFILE") == 0
        || strcmp(cmd, "IPRESOLVE") == 0
        || strcmp(cmd, "CIDPICK") == 0
        || strcmp(cmd, "PING") == 0;
}

static int diald_ask(const char *sock_path, const char *req, char *resp, size_t resp_sz)
{
    int fd;
    struct sockaddr_un addr;
    size_t len;
    ssize_t n, got = 0;
    struct pollfd pfd;

    fd = socket(AF_UNIX, SOCK_STREAM, 0);
    if (fd < 0) {
        return -1;
    }
    (void)fcntl(fd, F_SETFD, FD_CLOEXEC);

    memset(&addr, 0, sizeof(addr));
    addr.sun_family = AF_UNIX;
    if (strlen(sock_path) >= sizeof(addr.sun_path)) {
        close(fd);
        return -1;
    }
    memcpy(addr.sun_path, sock_path, strlen(sock_path) + 1);

    if (connect(fd, (struct sockaddr *)&addr, sizeof(addr)) != 0) {
        close(fd);
        return -1;
    }

    len = strlen(req);
    if (write(fd, req, len) != (ssize_t)len || write(fd, "\n", 1) != 1) {
        close(fd);
        return -1;
    }

    pfd.fd = fd;
    pfd.events = POLLIN;
    if (poll(&pfd, 1, 2000) <= 0) {
        close(fd);
        return -1;
    }

    resp[0] = '\0';
    while (got + 1 < (ssize_t)resp_sz) {
        n = read(fd, resp + got, resp_sz - 1 - (size_t)got);
        if (n < 0) {
            if (errno == EINTR) {
                continue;
            }
            close(fd);
            return -1;
        }
        if (n == 0) {
            break;
        }
        got += n;
        resp[got] = '\0';
        if (memchr(resp, '\n', (size_t)got) != NULL) {
            break;
        }
        pfd.events = POLLIN;
        if (poll(&pfd, 1, 500) <= 0) {
            break;
        }
    }
    close(fd);

    /* trim CR/LF */
    while (got > 0 && (resp[got - 1] == '\n' || resp[got - 1] == '\r')) {
        resp[--got] = '\0';
    }
    return got > 0 ? 0 : -1;
}

static int php_fallback(const char *cmd, int argc, char **argv)
{
    const char *root;
    const char *env_file;
    const char *php_bin;
    char script[512];
    char *exec_argv[64];
    int i = 0;
    int ai;

    root = getenv("OWNSWITCH_ROOT");
    if (root == NULL || root[0] == '\0') {
        root = "/opt/ownswitch/current";
    }
    env_file = getenv("OWNSWITCH_ENV_FILE");
    if (env_file == NULL || env_file[0] == '\0') {
        env_file = "/etc/ownswitch/ownswitch.env";
    }
    php_bin = getenv("OWNSWITCH_PHP_BIN");
    if (php_bin == NULL || php_bin[0] == '\0') {
        php_bin = "/usr/bin/php";
    }

    if (strcmp(cmd, "PING") == 0) {
        /* diald down — health check fails soft */
        fputs("PONG\n", stdout);
        return 1;
    }
    if (strcmp(cmd, "INVITE") == 0) {
        snprintf(script, sizeof(script), "%s/bin/dial-invite.php", root);
    } else if (strcmp(cmd, "GATE") == 0) {
        snprintf(script, sizeof(script), "%s/bin/dial-trunk-gate.php", root);
    } else if (strcmp(cmd, "PROFILE") == 0) {
        snprintf(script, sizeof(script), "%s/bin/dial-sip-profile.php", root);
    } else if (strcmp(cmd, "IPRESOLVE") == 0) {
        snprintf(script, sizeof(script), "%s/bin/dial-ip-resolve.php", root);
    } else if (strcmp(cmd, "SIPLIM") == 0) {
        snprintf(script, sizeof(script), "%s/bin/dial-sip-limit-check.php", root);
    } else if (strcmp(cmd, "CIDPICK") == 0) {
        snprintf(script, sizeof(script), "%s/bin/dial-callerid-pick.php", root);
    } else if (strcmp(cmd, "CLI") == 0) {
        snprintf(script, sizeof(script), "%s/bin/cli-restrict-check.php", root);
    } else {
        fprintf(stderr, "ERR unknown\n");
        return 1;
    }

    if (access(script, R_OK) != 0) {
        snprintf(script, sizeof(script), "/opt/ownswitch-src/bin/%s",
                 strrchr(script, '/') ? strrchr(script, '/') + 1 : "dial-invite.php");
    }

    setenv("OWNSWITCH_ENV_FILE", env_file, 1);

    exec_argv[i++] = (char *)php_bin;
    exec_argv[i++] = "-d";
    exec_argv[i++] = "opcache.enable_cli=1";
    exec_argv[i++] = "-d";
    exec_argv[i++] = "opcache.validate_timestamps=1";
    exec_argv[i++] = "-d";
    exec_argv[i++] = "memory_limit=128M";
    exec_argv[i++] = script;
    for (ai = 0; ai < argc && i < 62; ai++) {
        exec_argv[i++] = argv[ai];
    }
    exec_argv[i] = NULL;

    execv(php_bin, exec_argv);
    fprintf(stderr, "ERR php_fallback_failed errno=%d\n", errno);
    return 1;
}

int main(int argc, char **argv)
{
    const char *sock;
    char cmd[64];
    char req[REQ_MAX];
    char resp[RESP_MAX];
    size_t off;
    int i;

    if (argc < 2) {
        fprintf(stderr, "usage: os-dial-ask INVITE|GATE|PROFILE|IPRESOLVE|SIPLIM|CIDPICK|CLI|PING ...\n");
        return 1;
    }

    snprintf(cmd, sizeof(cmd), "%s", argv[1]);
    upper_cmd(cmd);

    off = 0;
    off += (size_t)snprintf(req + off, sizeof(req) - off, "%s", cmd);
    for (i = 2; i < argc; i++) {
        int n = snprintf(req + off, sizeof(req) - off, " %s", argv[i]);
        if (n < 0 || (size_t)n >= sizeof(req) - off) {
            fprintf(stderr, "ERR req_too_long\n");
            return 1;
        }
        off += (size_t)n;
    }

    sock = getenv("OWNSWITCH_DIALD_SOCK");
    if (sock == NULL || sock[0] == '\0') {
        sock = SOCK_DEFAULT;
    }

    if (diald_ask(sock, req, resp, sizeof(resp)) == 0) {
        if (strncmp(resp, "OK ", 3) == 0) {
            fputs(resp + 3, stdout);
            fputc('\n', stdout);
            return 0;
        }
        if (strncmp(resp, "ERR ", 4) == 0) {
            fputs(resp + 4, stdout);
            fputc('\n', stdout);
            return soft_err_cmd(cmd) ? 0 : 1;
        }
        /* unexpected — treat as soft payload */
        fputs(resp, stdout);
        fputc('\n', stdout);
        return 0;
    }

    /* diald down → PHP CLI fallback (preserves functions) */
    return php_fallback(cmd, argc - 2, argv + 2);
}
