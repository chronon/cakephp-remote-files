CREATE TABLE galleries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(255)
);

CREATE TABLE uploads (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    gallery_id INTEGER,
    filename VARCHAR(255),
    remote VARCHAR(255),
    extension VARCHAR(10)
);
