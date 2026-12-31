"use strict";

// A tiny SMTP server on this machine, so tests send through the real mail
// library without sending real mail. It offers no TLS. `messages` holds what
// arrived; `accept` decides which user name and password get in.
const net = require("node:net");

function startSmtpServer({
  accept = () => true,
  auth = false,
  host = "127.0.0.1",
  port = 0,
} = {}) {
  const messages = [];
  const server = net.createServer((socket) => {
    let buffer = "";
    let data = null;
    let to = [];
    const say = (line) => socket.write(line + "\r\n");
    socket.on("error", () => {});
    say("220 test ESMTP");
    const onLine = (line) => {
      if (data !== null) {
        if (line === ".") {
          messages.push({ to: to, raw: data.join("\n") });
          data = null;
          to = [];
          return say("250 taken");
        }
        data.push(line.replace(/^\.\./, "."));
        return;
      }
      const verb = line.slice(0, 4).toUpperCase();
      if (verb === "EHLO") {
        return auth
          ? socket.write("250-test\r\n250 AUTH PLAIN\r\n")
          : say("250 test");
      }
      if (verb === "AUTH") {
        const [, user, pass] = Buffer.from(line.split(" ")[2] || "", "base64")
          .toString()
          .split("\u0000");
        return say(accept(user, pass) ? "235 in" : "535 no");
      }
      if (verb === "RCPT") {
        to.push(/<(.*)>/.exec(line)[1]);
      }
      if (verb === "DATA") {
        data = [];
        return say("354 go on");
      }
      say(verb === "QUIT" ? "221 bye" : "250 ok");
      if (verb === "QUIT") {
        socket.end();
      }
    };
    socket.on("data", (chunk) => {
      buffer += chunk;
      const lines = buffer.split("\r\n");
      buffer = lines.pop();
      lines.forEach(onLine);
    });
  });
  return new Promise((resolve) => {
    server.listen(port, host, () =>
      resolve({
        port: server.address().port,
        messages: messages,
        close: () => new Promise((done) => server.close(done)),
      }),
    );
  });
}

module.exports = { startSmtpServer };
