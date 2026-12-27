-- Virtuelle Maschinen (Incus). Adressen, Ports und Zustand führt der root-Helfer sernuvio-vm;
-- hier steht, wem eine Maschine gehört und wie groß sie ist.
CREATE TABLE vms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_id INTEGER REFERENCES users(id) ON DELETE RESTRICT,
    name VARCHAR(40) NOT NULL,
    type VARCHAR(10) NOT NULL,
    image VARCHAR(40) NOT NULL,
    cpu INTEGER NOT NULL,
    memory_mb INTEGER NOT NULL,
    disk_gb INTEGER NOT NULL,
    -- 1: Löschen ist beauftragt. Die Zeile verschwindet, sobald es die Maschine nicht mehr gibt
    deleting INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX vms_owner ON vms(owner_id);

ALTER TABLE plans ADD COLUMN max_vms INTEGER NOT NULL DEFAULT 1;
ALTER TABLE plans ADD COLUMN max_vm_cpu INTEGER NOT NULL DEFAULT 1;
ALTER TABLE plans ADD COLUMN max_vm_memory_mb INTEGER NOT NULL DEFAULT 1024;
ALTER TABLE plans ADD COLUMN max_vm_disk_gb INTEGER NOT NULL DEFAULT 20;

ALTER TABLE users ADD COLUMN max_vms INTEGER;
ALTER TABLE users ADD COLUMN max_vm_cpu INTEGER;
ALTER TABLE users ADD COLUMN max_vm_memory_mb INTEGER;
ALTER TABLE users ADD COLUMN max_vm_disk_gb INTEGER;
