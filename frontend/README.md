# Blood Repository frontend

Start Laravel from the project root with `.\start.cmd` and open http://127.0.0.1:8000/. See [local testing](TESTING.md) for setup and test accounts.

| URL | Purpose |
| --- | --- |
| `/` | Public home |
| `/availability` | Approved public inventory snapshots |
| `/workspace` | Staff sign-in and authorized operations |
| `/recovery` | Password assistance |

The staff workspace loads records through the versioned Laravel API. Its hash routes support direct links and browser history. The retired demo's role previews and simulated operational records have been removed. Use Laravel for all connected workflows.

See [staff workflows](IMPROVEMENTS.md), the [API guide](../docs/API-GUIDE.md), and the [forecast guide](../docs/ML-GUIDE.md).
